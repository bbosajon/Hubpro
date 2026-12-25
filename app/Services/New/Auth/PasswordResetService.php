<?php

namespace App\Services\New\Auth;

use App\Enums\UserType;
use App\Models\PasswordReset;
use App\Services\BaseService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class PasswordResetService extends BaseService
{
    public const USER_TYPE_CUSTOMER = UserType::CUSTOMER;

    public const REASON_OTP_INVALID = 'otp_invalid';

    public const REASON_OTP_EXPIRED = 'otp_expired';

    public const REASON_OTP_BLOCKED = 'otp_blocked';

    public const LINK_TOKEN_LIFETIME = 3600;

    public const DEFAULT_BLOCK_SECONDS = 600;

    private const TOKEN_LENGTH = 120;

    private const RESET_TOKEN_LENGTH = 64;

    private const OTP_MIN = 100000;

    private const OTP_MAX = 999999;

    private const LIVE_APP_MODE = 'live';

    private const OTP_DEV_TOKEN = '123456';

    private const OTP_FAILURE_WINDOW_SECONDS = 86400;

    private const DAILY_OTP_FAILURE_LIMIT = 20;

    private const OTP_FAILURE_LIMITER_PREFIX = 'password-reset-otp-failures:';

    public function __construct(PasswordReset $passwordReset)
    {
        parent::__construct($passwordReset);
    }

    public function create(array $data): ?Model
    {
        return $this->query()->create([
            'identity' => $data['identity'],
            'token' => $this->hashedToken(token: $data['token'] ?? Str::random(self::TOKEN_LENGTH)),
            'user_type' => $data['user_type'],
            'created_at' => now(),
        ]);
    }

    public function find(mixed $id, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->find($id);
    }

    public function findByIdentity(string $identity, string $userType): ?Model
    {
        return $this->query()
            ->where('user_type', $userType)
            ->where('identity', $identity)
            ->latest('created_at')
            ->first();
    }

    public function issueOtp(string $identity, string $userType, ?string $token = null): string
    {
        $token ??= $this->generateOtp();

        $this->replaceOtpRow(identity: $identity, userType: $userType, storedToken: $this->hashedToken(token: $token));

        return $token;
    }

    public function issueFirebaseSession(string $identity, string $userType, string $sessionInfo): void
    {
        $this->replaceOtpRow(identity: $identity, userType: $userType, storedToken: $sessionInfo);
    }

    private function replaceOtpRow(string $identity, string $userType, string $storedToken): void
    {
        $previous = $this->findByIdentity(identity: $identity, userType: $userType);

        $this->deleteByIdentity(identity: $identity, userType: $userType);

        $this->query()->create([
            'identity' => $identity,
            'user_type' => $userType,
            'token' => $storedToken,
            'created_at' => now(),
        ] + $this->carriedFailureColumns(previous: $previous));
    }

    private function carriedFailureColumns(?Model $previous): array
    {
        if ($previous === null || $previous->expires_at !== null) {
            return [];
        }

        if ($previous->is_temp_blocked) {
            return [
                'otp_hit_count' => $previous->otp_hit_count,
                'is_temp_blocked' => 1,
                'temp_block_time' => $previous->temp_block_time,
            ];
        }

        $isInsideFailureWindow = $previous->created_at !== null
            && $previous->created_at->diffInSeconds(now(), false) <= self::OTP_FAILURE_WINDOW_SECONDS;

        return $isInsideFailureWindow ? ['otp_hit_count' => (int) $previous->otp_hit_count] : [];
    }

    public function usesDevOtp(): bool
    {
        return config('app.mode') !== self::LIVE_APP_MODE && app()->environment('local', 'testing');
    }

    public function generateOtp(): string
    {
        return $this->usesDevOtp() ? self::OTP_DEV_TOKEN : (string) random_int(self::OTP_MIN, self::OTP_MAX);
    }

    public function secondsUntilResendAllowed(string $identity, string $userType, int $resendSeconds): int
    {
        $reset = $this->findByIdentity(identity: $identity, userType: $userType);

        if ($reset === null || $reset->created_at === null) {
            return 0;
        }

        $remaining = $resendSeconds - $reset->created_at->diffInSeconds(now(), false);

        return $remaining > 0 ? (int) ceil($remaining) : 0;
    }

    public function secondsUntilUnblocked(string $identity, string $userType, int $blockSeconds): int
    {
        $failureLimiterKey = $this->failureLimiterKey(identity: $identity, userType: $userType);

        if (RateLimiter::tooManyAttempts($failureLimiterKey, self::DAILY_OTP_FAILURE_LIMIT)) {
            return max(1, RateLimiter::availableIn($failureLimiterKey));
        }

        $reset = $this->findByIdentity(identity: $identity, userType: $userType);

        if ($reset === null || ! $reset->is_temp_blocked || $reset->temp_block_time === null) {
            return 0;
        }

        $remaining = $blockSeconds - $reset->temp_block_time->diffInSeconds(now(), false);

        if ($remaining > 0) {
            return (int) ceil($remaining);
        }

        $this->query()->where('id', $reset->id)->update([
            'otp_hit_count' => 0,
            'is_temp_blocked' => 0,
            'temp_block_time' => null,
        ]);

        return 0;
    }

    public function verifyOtp(string $identity, string $userType, string $token, int $maxAttempts, int $expirySeconds, int $blockSeconds = self::DEFAULT_BLOCK_SECONDS): ?string
    {
        $reset = $this->findByIdentity(identity: $identity, userType: $userType);

        if ($reset === null || $reset->expires_at !== null) {
            return self::REASON_OTP_INVALID;
        }

        if ($this->secondsUntilUnblocked(identity: $identity, userType: $userType, blockSeconds: $blockSeconds) > 0) {
            return self::REASON_OTP_BLOCKED;
        }

        if (! hash_equals((string) $reset->token, $this->hashedToken(token: $token))) {
            $this->applyOtpFailure(reset: $reset, maxAttempts: $maxAttempts);

            return self::REASON_OTP_INVALID;
        }

        if ($reset->created_at !== null && $reset->created_at->diffInSeconds(now(), false) > $expirySeconds) {
            return self::REASON_OTP_EXPIRED;
        }

        return null;
    }

    public function issueResetLinkToken(string $identity, string $userType): string
    {
        $token = Str::random(self::RESET_TOKEN_LENGTH);

        $this->deleteByIdentity(identity: $identity, userType: $userType);

        $this->query()->create([
            'identity' => $identity,
            'user_type' => $userType,
            'token' => $this->hashedToken(token: $token),
            'created_at' => now(),
            'expires_at' => now()->addSeconds(self::LINK_TOKEN_LIFETIME),
        ]);

        return $token;
    }

    public function isLinkTokenExpired(Model $reset, int $expirySeconds = self::LINK_TOKEN_LIFETIME): bool
    {
        if ($reset->expires_at !== null && $reset->expires_at->isPast()) {
            return true;
        }

        return $reset->created_at !== null && $reset->created_at->diffInSeconds(now(), false) > $expirySeconds;
    }

    public function findByResetToken(string $token, string $userType): ?Model
    {
        $storedToken = $this->hashedToken(token: $token);
        $reset = $this->query()
            ->where('user_type', $userType)
            ->whereNotNull('expires_at')
            ->where('token', $storedToken)
            ->first();

        return $reset !== null && hash_equals((string) $reset->token, $storedToken) ? $reset : null;
    }

    public function isResetTokenValid(?Model $reset, string $token): bool
    {
        return $reset !== null
            && $reset->expires_at !== null
            && hash_equals((string) $reset->token, $this->hashedToken(token: $token))
            && ! $this->isLinkTokenExpired(reset: $reset);
    }

    public function registerOtpFailure(string $identity, string $userType, int $maxAttempts): void
    {
        $reset = $this->findByIdentity(identity: $identity, userType: $userType);

        if ($reset !== null) {
            $this->applyOtpFailure(reset: $reset, maxAttempts: $maxAttempts);
        }
    }

    public function deleteByIdentity(string $identity, string $userType): bool
    {
        return (bool) $this->query()
            ->where('user_type', $userType)
            ->where('identity', $identity)
            ->delete();
    }

    public function delete(mixed $id): bool
    {
        return (bool) $this->query()->where('id', $id)->delete();
    }

    private function hashedToken(string $token): string
    {
        return hash('sha256', $token);
    }

    private function failureLimiterKey(string $identity, string $userType): string
    {
        return self::OTP_FAILURE_LIMITER_PREFIX.$userType.':'.hash('sha256', mb_strtolower(trim($identity)));
    }

    private function applyOtpFailure(Model $reset, int $maxAttempts): void
    {
        RateLimiter::hit($this->failureLimiterKey(identity: (string) $reset->identity, userType: (string) $reset->user_type), self::OTP_FAILURE_WINDOW_SECONDS);

        $this->query()->where('id', $reset->id)->increment('otp_hit_count');

        $hitCount = (int) $this->query()->where('id', $reset->id)->value('otp_hit_count');

        if ($hitCount >= $maxAttempts) {
            $this->query()->where('id', $reset->id)->update([
                'is_temp_blocked' => 1,
                'temp_block_time' => now(),
            ]);
        }
    }
}

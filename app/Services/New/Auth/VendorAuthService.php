<?php

namespace App\Services\New\Auth;

use App\Enums\UserType;
use App\Enums\VendorStatus;
use App\Models\Seller;
use App\Traits\FileManagerTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

class VendorAuthService extends AuthService
{
    use FileManagerTrait {
        update as updateFile;
        delete as deleteFile;
    }

    public const REASON_SUSPENDED = 'suspended';

    public const REASON_REJECTED = 'rejected';

    private const IMAGE_DIRECTORY = 'seller/';

    private const TOKEN_LENGTH = 50;

    private const TOKEN_LIFETIME_DAYS = 90;

    public function __construct(Seller $seller)
    {
        parent::__construct($seller);
    }

    protected function identityColumns(): array
    {
        return ['email', 'phone'];
    }

    public function userType(): string
    {
        return UserType::SELLER;
    }

    public function findByAccessToken(string $token, array $relations = []): ?Model
    {
        return $this->query()->with($relations)->where('auth_token', hash('sha256', $token))
            ->where(fn ($query) => $query->whereNull('auth_token_expires_at')->orWhere('auth_token_expires_at', '>', now()))
            ->first();
    }

    public function create(array $data, ?UploadedFile $image = null): ?Model
    {
        return $this->query()->create([
            'f_name' => $data['f_name'],
            'l_name' => $data['l_name'],
            'phone' => $data['phone'],
            'email' => $data['email'],
            'password' => bcrypt($data['password']),
            'status' => VendorStatus::PENDING,
            'image' => $image === null ? null : $this->upload(dir: self::IMAGE_DIRECTORY, format: 'webp', image: $image),
        ]);
    }

    public function issueAccessToken(Model $account): string
    {
        $token = Str::random(self::TOKEN_LENGTH);

        $this->query()->where('id', $account->id)->update([
            'auth_token' => hash('sha256', $token),
            'auth_token_expires_at' => now()->addDays(self::TOKEN_LIFETIME_DAYS),
        ]);

        return $token;
    }

    public function revokeAccessToken(Model $account): bool
    {
        return (bool) $this->query()->where('id', $account->id)->update([
            'auth_token' => null,
            'auth_token_expires_at' => null,
            'cm_firebase_token' => null,
        ]);
    }

    public function clearWebPushToken(mixed $id): bool
    {
        return (bool) $this->query()->where('id', $id)->update(['cm_firebase_token_web' => null]);
    }

    public function updatePassword(mixed $id, string $password): bool
    {
        $updated = parent::updatePassword(id: $id, password: $password);

        $this->query()->where('id', $id)->update([
            'auth_token' => null,
            'auth_token_expires_at' => null,
        ]);

        return $updated;
    }

    public function accountStatusReason(Model $account): ?string
    {
        return match ($account->status) {
            VendorStatus::APPROVED => null,
            VendorStatus::PENDING => self::REASON_PENDING_APPROVAL,
            VendorStatus::SUSPENDED => self::REASON_SUSPENDED,
            VendorStatus::REJECTED => self::REASON_REJECTED,
            default => self::REASON_NOT_APPROVED,
        };
    }

    public function secondsUntilLoginAllowed(string $identity, ?Model $account, int $maxAttempts, int $blockSeconds): int
    {
        if ($account === null) {
            return parent::secondsUntilLoginAllowed($this->normalizeIdentity($identity), $account, $maxAttempts, $blockSeconds);
        }

        if ((int) $account->is_temp_blocked !== 1 || $account->temp_block_time === null) {
            return 0;
        }

        $remaining = $blockSeconds - $account->temp_block_time->diffInSeconds(now(), false);

        if ($remaining > 0) {
            return (int) ceil($remaining);
        }

        $this->clearLoginFailures(identity: $identity, account: $account);

        return 0;
    }

    public function registerLoginFailure(string $identity, ?Model $account, int $maxAttempts, int $blockSeconds): void
    {
        if ($account === null) {
            parent::registerLoginFailure($this->normalizeIdentity($identity), $account, $maxAttempts, $blockSeconds);

            return;
        }

        $this->query()->where('id', $account->id)->increment('login_hit_count');

        if ((int) $this->query()->where('id', $account->id)->value('login_hit_count') >= $maxAttempts) {
            $this->query()->where('id', $account->id)->update([
                'is_temp_blocked' => 1,
                'temp_block_time' => now(),
            ]);
        }
    }

    public function clearLoginFailures(string $identity, ?Model $account): void
    {
        if ($account === null) {
            parent::clearLoginFailures($this->normalizeIdentity($identity), $account);

            return;
        }

        $this->query()->where('id', $account->id)->update([
            'login_hit_count' => 0,
            'is_temp_blocked' => 0,
            'temp_block_time' => null,
        ]);
    }

    private function normalizeIdentity(string $identity): string
    {
        return Str::lower(trim($identity));
    }
}

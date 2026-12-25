<?php

namespace Tests\Feature\Auth;

use App\Enums\UserType;
use App\Models\PasswordReset;
use App\Providers\RouteServiceProvider;
use App\Services\New\Auth\PasswordResetService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PasswordResetTokenStorageTest extends TestCase
{
    use DatabaseTransactions;

    private const OTP = '482913';

    private const MAX_ATTEMPTS = 5;

    private const EXPIRY_SECONDS = 300;

    private const BLOCK_SECONDS = 600;

    private const DAILY_FAILURE_LIMIT = 20;

    private PasswordResetService $resets;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->resets = app(PasswordResetService::class);
    }

    public static function userTypes(): array
    {
        return [
            'customer' => [UserType::CUSTOMER],
            'vendor' => [UserType::SELLER],
            'admin' => [UserType::ADMIN],
            'delivery man' => [UserType::DELIVERY_MAN],
        ];
    }

    #[DataProvider('userTypes')]
    public function test_an_otp_is_stored_hashed_and_only_the_raw_value_verifies(string $userType): void
    {
        $identity = $this->uniqueIdentity();

        $otp = $this->resets->issueOtp(identity: $identity, userType: $userType, token: self::OTP);

        $this->assertSame(self::OTP, $otp);
        $this->assertSame(hash('sha256', self::OTP), $this->storedToken(identity: $identity, userType: $userType));
        $this->assertSame(PasswordResetService::REASON_OTP_INVALID, $this->verify(identity: $identity, userType: $userType, otp: hash('sha256', self::OTP)));
        $this->assertNull($this->verify(identity: $identity, userType: $userType, otp: self::OTP));
    }

    #[DataProvider('userTypes')]
    public function test_a_reset_token_is_stored_hashed_and_found_only_by_its_raw_value(string $userType): void
    {
        $identity = $this->uniqueIdentity();

        $token = $this->resets->issueResetLinkToken(identity: $identity, userType: $userType);
        $reset = $this->resets->findByIdentity(identity: $identity, userType: $userType);

        $this->assertSame(hash('sha256', $token), $reset->token);
        $this->assertSame($reset->id, $this->resets->findByResetToken(token: $token, userType: $userType)?->id);
        $this->assertNull($this->resets->findByResetToken(token: $reset->token, userType: $userType));
        $this->assertTrue($this->resets->isResetTokenValid(reset: $reset, token: $token));
        $this->assertFalse($this->resets->isResetTokenValid(reset: $reset, token: $reset->token));
    }

    public function test_a_created_row_and_a_firebase_session_keep_their_own_storage(): void
    {
        $customerIdentity = $this->uniqueIdentity();
        $firebaseIdentity = $this->uniqueIdentity();

        $this->resets->create(data: ['identity' => $customerIdentity, 'user_type' => UserType::CUSTOMER]);
        $this->resets->issueFirebaseSession(identity: $firebaseIdentity, userType: UserType::CUSTOMER, sessionInfo: 'firebase-session-info');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $this->storedToken(identity: $customerIdentity, userType: UserType::CUSTOMER));
        $this->assertSame('firebase-session-info', $this->storedToken(identity: $firebaseIdentity, userType: UserType::CUSTOMER));
    }

    #[DataProvider('userTypes')]
    public function test_failed_guesses_survive_a_reissued_otp_and_block_at_the_limit(string $userType): void
    {
        $identity = $this->uniqueIdentity();
        $this->resets->issueOtp(identity: $identity, userType: $userType, token: self::OTP);

        foreach (range(1, self::MAX_ATTEMPTS - 1) as $attempt) {
            $this->verify(identity: $identity, userType: $userType, otp: '000000');
        }

        $this->resets->issueOtp(identity: $identity, userType: $userType, token: self::OTP);
        $this->assertSame(self::MAX_ATTEMPTS - 1, (int) PasswordReset::query()->where(['identity' => $identity, 'user_type' => $userType])->value('otp_hit_count'));

        $this->verify(identity: $identity, userType: $userType, otp: '000000');

        $this->assertGreaterThan(0, $this->resets->secondsUntilUnblocked(identity: $identity, userType: $userType, blockSeconds: self::BLOCK_SECONDS));
        $this->assertSame(PasswordResetService::REASON_OTP_BLOCKED, $this->verify(identity: $identity, userType: $userType, otp: self::OTP));
    }

    public function test_failed_guesses_older_than_the_window_do_not_carry_over(): void
    {
        $identity = $this->uniqueIdentity();
        $this->resets->issueOtp(identity: $identity, userType: UserType::CUSTOMER, token: self::OTP);
        $this->verify(identity: $identity, userType: UserType::CUSTOMER, otp: '000000');
        PasswordReset::query()->where('identity', $identity)->update(['created_at' => now()->subDays(2)]);

        $this->resets->issueOtp(identity: $identity, userType: UserType::CUSTOMER, token: self::OTP);

        $this->assertSame(0, (int) PasswordReset::query()->where('identity', $identity)->value('otp_hit_count'));
    }

    #[DataProvider('userTypes')]
    public function test_an_account_is_capped_after_a_day_of_failed_guesses_even_without_a_temporary_block(string $userType): void
    {
        $identity = $this->uniqueIdentity();
        $this->resets->issueOtp(identity: $identity, userType: $userType, token: self::OTP);

        foreach (range(1, self::DAILY_FAILURE_LIMIT) as $attempt) {
            $this->resets->verifyOtp(identity: $identity, userType: $userType, token: '000000', maxAttempts: 1000, expirySeconds: self::EXPIRY_SECONDS, blockSeconds: self::BLOCK_SECONDS);
        }

        $this->resets->issueOtp(identity: $identity, userType: $userType, token: self::OTP);

        $this->assertGreaterThan(0, $this->resets->secondsUntilUnblocked(identity: $identity, userType: $userType, blockSeconds: self::BLOCK_SECONDS));
        $this->assertSame(PasswordResetService::REASON_OTP_BLOCKED, $this->resets->verifyOtp(identity: $identity, userType: $userType, token: self::OTP, maxAttempts: 1000, expirySeconds: self::EXPIRY_SECONDS, blockSeconds: self::BLOCK_SECONDS));
    }

    public function test_the_auth_limiters_count_an_email_in_any_letter_case_as_one_identity(): void
    {
        foreach ([RouteServiceProvider::LIMITER_AUTH_LOGIN, RouteServiceProvider::LIMITER_AUTH_OTP_SEND, RouteServiceProvider::LIMITER_AUTH_OTP_VERIFY] as $limiterName) {
            $limiter = RateLimiter::limiter($limiterName);

            $upperKeys = array_map(fn ($limit): string => (string) $limit->key, $limiter(Request::create('/', 'POST', ['identity' => ' Rider@Example.TEST '])));
            $lowerKeys = array_map(fn ($limit): string => (string) $limit->key, $limiter(Request::create('/', 'POST', ['identity' => 'rider@example.test'])));

            $this->assertSame($lowerKeys, $upperKeys, $limiterName);
        }
    }

    private function verify(string $identity, string $userType, string $otp): ?string
    {
        return $this->resets->verifyOtp(
            identity: $identity,
            userType: $userType,
            token: $otp,
            maxAttempts: self::MAX_ATTEMPTS,
            expirySeconds: self::EXPIRY_SECONDS,
            blockSeconds: self::BLOCK_SECONDS,
        );
    }

    private function storedToken(string $identity, string $userType): ?string
    {
        return PasswordReset::query()->where(['identity' => $identity, 'user_type' => $userType])->value('token');
    }

    private function uniqueIdentity(): string
    {
        return 'reset-'.Str::lower(Str::random(12)).'@example.test';
    }
}

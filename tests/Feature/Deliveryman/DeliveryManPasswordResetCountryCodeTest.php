<?php

namespace Tests\Feature\Deliveryman;

use App\Enums\UserType;
use App\Events\DeliverymanPasswordResetEvent;
use App\Events\OtpSmsEvent;
use App\Models\DeliveryMan;
use App\Services\New\Auth\PasswordResetService;
use App\Services\New\BusinessSettingService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DeliveryManPasswordResetCountryCodeTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const FORGOT_URI = 'api/v6/delivery-man/auth/password/forgot';

    private const VERIFY_URI = 'api/v6/delivery-man/auth/password/verify-otp';

    private const RESET_URI = 'api/v6/delivery-man/auth/password/reset';

    private const OTP = '482913';

    private const OLD_PASSWORD = 'Old#Pass1234';

    private const NEW_PASSWORD = 'New#Pass1234';

    private PasswordResetService $resets;

    private BusinessSettingService $settings;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->settings = app(BusinessSettingService::class);
        $this->useResetChannel(channel: 'phone');
        $this->settings->updateOrInsert(params: ['type' => 'maximum_otp_hit'], data: ['value' => 5]);
        $this->settings->updateOrInsert(params: ['type' => 'temporary_block_time'], data: ['value' => 600]);
        $this->settings->updateOrInsert(params: ['type' => 'otp_resend_time'], data: ['value' => 0]);
        $this->settings->updateOrInsert(params: ['type' => 'mail_config'], data: ['value' => json_encode(['status' => 1])]);
        Cache::flush();
        RequestMemo::flush();

        $this->resets = app(PasswordResetService::class);
        $this->withHeader('lang', 'en');
    }

    public function test_forgot_password_sends_the_otp_to_the_delivery_man_under_the_sent_country_code_and_binds_it_to_his_id(): void
    {
        Event::fake([OtpSmsEvent::class]);
        $phone = $this->uniquePhone();
        $this->createDeliveryMan(phone: $phone, countryCode: '880');
        $indiaRider = $this->createDeliveryMan(phone: $phone, countryCode: '+91');

        $this->postJson(self::FORGOT_URI, ['identity' => $phone, 'country_code' => '91'])->assertOk();

        Event::assertDispatched(OtpSmsEvent::class, fn (OtpSmsEvent $event): bool => $event->phone === '+91'.$phone);
        Event::assertDispatchedTimes(OtpSmsEvent::class, 1);
        $this->assertSame(['delivery_man:'.$indiaRider->id], DB::table('password_resets')->where('user_type', UserType::DELIVERY_MAN)->whereIn('identity', ['delivery_man:'.$indiaRider->id, $phone, '+91'.$phone])->pluck('identity')->all());
    }

    public function test_verify_otp_returns_a_single_use_reset_token_and_reset_never_accepts_the_otp(): void
    {
        Event::fake([OtpSmsEvent::class]);
        $deliveryMan = $this->createDeliveryMan(phone: $this->uniquePhone(), countryCode: '880');

        $this->postJson(self::FORGOT_URI, ['identity' => $deliveryMan->phone, 'country_code' => '+880'])->assertOk();
        $otp = $this->dispatchedSmsOtp();

        $this->putJson(self::RESET_URI, ['identity' => $deliveryMan->phone, 'country_code' => '+880', 'otp' => $otp, 'password' => self::NEW_PASSWORD, 'confirm_password' => self::NEW_PASSWORD])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.error_code', 'reset_token');

        $resetToken = $this->postJson(self::VERIFY_URI, ['identity' => $deliveryMan->phone, 'country_code' => '+880', 'otp' => $otp])
            ->assertOk()
            ->assertJsonPath('identical_code', 'otp_verified_200')
            ->json('content.reset_token');
        $this->assertIsString($resetToken);
        $this->assertNotSame($otp, $resetToken);

        $this->postJson(self::VERIFY_URI, ['identity' => $deliveryMan->phone, 'country_code' => '+880', 'otp' => $otp])
            ->assertStatus(422)
            ->assertJsonPath('identical_code', 'otp_invalid_422');

        $this->putJson(self::RESET_URI, $this->resetPayload(phone: $deliveryMan->phone, countryCode: '+880', resetToken: $resetToken))->assertOk();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $deliveryMan->refresh()->password));

        $this->putJson(self::RESET_URI, $this->resetPayload(phone: $deliveryMan->phone, countryCode: '+880', resetToken: $resetToken))
            ->assertStatus(422)
            ->assertJsonPath('identical_code', 'password_reset_token_invalid_422');
    }

    public function test_an_email_otp_for_a_split_number_never_resets_the_delivery_man_with_the_same_full_number(): void
    {
        Event::fake([DeliverymanPasswordResetEvent::class]);
        $this->useResetChannel(channel: 'email');
        $attacker = $this->createDeliveryMan(phone: '712345678', countryCode: '8801');
        $victim = $this->createDeliveryMan(phone: '1712345678', countryCode: '880');

        $this->postJson(self::FORGOT_URI, ['identity' => '712345678', 'country_code' => '8801'])->assertOk();
        $otp = $this->dispatchedEmailOtp(email: $attacker->email);

        $this->postJson(self::VERIFY_URI, ['identity' => '1712345678', 'country_code' => '880', 'otp' => $otp])
            ->assertStatus(422)
            ->assertJsonPath('identical_code', 'otp_invalid_422');

        $attackerToken = $this->postJson(self::VERIFY_URI, ['identity' => '712345678', 'country_code' => '8801', 'otp' => $otp])->assertOk()->json('content.reset_token');

        $this->putJson(self::RESET_URI, $this->resetPayload(phone: '1712345678', countryCode: '880', resetToken: $attackerToken))
            ->assertStatus(422)
            ->assertJsonPath('identical_code', 'password_reset_token_invalid_422');
        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $victim->refresh()->password));
    }

    public function test_an_otp_never_crosses_to_another_delivery_man_when_the_country_code_is_left_out(): void
    {
        $phone = $this->uniquePhone();
        $attacker = $this->createDeliveryMan(phone: $phone, countryCode: '+91');
        $victim = $this->createDeliveryMan(phone: $phone, countryCode: '880');
        $this->resets->issueOtp(identity: 'delivery_man:'.$attacker->id, userType: UserType::DELIVERY_MAN, token: self::OTP);

        foreach ([self::FORGOT_URI => ['identity' => $phone], self::VERIFY_URI => ['identity' => $phone, 'otp' => self::OTP]] as $uri => $payload) {
            $this->postJson($uri, $payload)
                ->assertStatus(422)
                ->assertJsonPath('identical_code', 'country_code_required_422');
        }

        $this->putJson(self::RESET_URI, $this->resetPayload(phone: $phone, countryCode: null, resetToken: Str::random(64)))
            ->assertStatus(422)
            ->assertJsonPath('identical_code', 'country_code_required_422');

        $this->postJson(self::VERIFY_URI, ['identity' => $phone, 'country_code' => '880', 'otp' => self::OTP])
            ->assertStatus(422)
            ->assertJsonPath('identical_code', 'otp_invalid_422');
        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $victim->refresh()->password));
    }

    public function test_an_unknown_account_answers_like_a_known_one_on_verify_and_reset(): void
    {
        $known = $this->createDeliveryMan(phone: $this->uniquePhone(), countryCode: '880');

        foreach ([$this->uniquePhone(), $known->phone] as $phone) {
            $this->postJson(self::VERIFY_URI, ['identity' => $phone, 'country_code' => '880', 'otp' => self::OTP])
                ->assertStatus(422)
                ->assertJsonPath('identical_code', 'otp_invalid_422')
                ->assertJsonPath('errors.0.error_code', 'otp_invalid');

            $this->putJson(self::RESET_URI, $this->resetPayload(phone: $phone, countryCode: '880', resetToken: Str::random(64)))
                ->assertStatus(422)
                ->assertJsonPath('identical_code', 'password_reset_token_invalid_422')
                ->assertJsonPath('errors.0.error_code', 'reset_token_invalid');
        }
    }

    public function test_a_delivery_man_saved_without_a_code_resets_with_a_code_and_without_one(): void
    {
        foreach (['880', null] as $countryCode) {
            $deliveryMan = $this->createDeliveryMan(phone: $this->uniquePhone(), countryCode: null);
            $this->resets->issueOtp(identity: 'delivery_man:'.$deliveryMan->id, userType: UserType::DELIVERY_MAN, token: self::OTP);

            $resetToken = $this->postJson(self::VERIFY_URI, array_filter(['identity' => $deliveryMan->phone, 'country_code' => $countryCode, 'otp' => self::OTP]))
                ->assertOk()
                ->json('content.reset_token');

            $this->putJson(self::RESET_URI, $this->resetPayload(phone: $deliveryMan->phone, countryCode: $countryCode, resetToken: $resetToken))->assertOk();
            $this->assertTrue(Hash::check(self::NEW_PASSWORD, $deliveryMan->refresh()->password), (string) $countryCode);
        }
    }

    private function useResetChannel(string $channel): void
    {
        $this->settings->updateOrInsert(params: ['type' => 'deliveryman_forgot_password_method'], data: ['value' => $channel]);
        Cache::flush();
        RequestMemo::flush();
    }

    private function dispatchedSmsOtp(): string
    {
        $otp = null;
        Event::assertDispatched(OtpSmsEvent::class, function (OtpSmsEvent $event) use (&$otp): bool {
            $otp = $event->otp;

            return true;
        });

        return (string) $otp;
    }

    private function dispatchedEmailOtp(string $email): string
    {
        $otp = null;
        Event::assertDispatched(DeliverymanPasswordResetEvent::class, function (DeliverymanPasswordResetEvent $event) use (&$otp, $email): bool {
            $otp = $event->data['verificationCode'];

            return $event->email === $email;
        });

        return (string) $otp;
    }

    private function resetPayload(string $phone, ?string $countryCode, string $resetToken): array
    {
        return array_filter([
            'identity' => $phone,
            'country_code' => $countryCode,
            'reset_token' => $resetToken,
            'password' => self::NEW_PASSWORD,
            'confirm_password' => self::NEW_PASSWORD,
        ], static fn ($value): bool => $value !== null);
    }

    private function createDeliveryMan(string $phone, ?string $countryCode): DeliveryMan
    {
        $deliveryMan = new DeliveryMan;
        $deliveryMan->forceFill([
            'seller_id' => 0,
            'f_name' => 'Reset',
            'l_name' => 'Rider',
            'country_code' => $countryCode,
            'phone' => $phone,
            'email' => 'reset-rider-'.Str::lower(Str::random(10)).'@example.test',
            'password' => Hash::make(self::OLD_PASSWORD),
            'is_active' => 1,
        ])->save();

        return $deliveryMan;
    }

    private function uniquePhone(): string
    {
        return '18'.random_int(10000000, 99999999);
    }
}

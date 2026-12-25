<?php

namespace Tests\Feature\Auth;

use App\Enums\UserType;
use App\Events\OtpSmsEvent;
use App\Events\PasswordResetEvent;
use App\Models\PasswordReset;
use App\Models\Seller;
use App\Services\New\BusinessSettingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorApiForgotPasswordChannelTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ENDPOINT = 'api/v6/seller/auth/password/forgot';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->putSetting(type: 'otp_resend_time', value: 0);
    }

    public function test_the_email_channel_mails_a_reset_link_and_sends_no_sms(): void
    {
        $this->putSetting(type: 'vendor_forgot_password_method', value: 'email');
        $this->putSetting(type: 'mail_config', value: json_encode(['status' => 1]));
        $seller = $this->seller();
        Event::fake([PasswordResetEvent::class, OtpSmsEvent::class]);

        $this->postJson(self::ENDPOINT, ['identity' => $seller->email])
            ->assertOk()
            ->assertJsonPath('identical_code', 'password_reset_link_sent_200')
            ->assertJsonPath('content.channel', 'email');

        Event::assertDispatched(PasswordResetEvent::class, fn (PasswordResetEvent $event): bool => $event->email === $seller->email);
        Event::assertNotDispatched(OtpSmsEvent::class);
        $this->assertTrue(PasswordReset::query()->where(['identity' => $seller->email, 'user_type' => UserType::SELLER])->exists());
    }

    public function test_the_email_channel_answers_503_when_no_mail_service_is_active(): void
    {
        $this->putSetting(type: 'vendor_forgot_password_method', value: 'email');
        $this->putSetting(type: 'mail_config', value: json_encode(['status' => 0]));
        $this->putSetting(type: 'mail_config_sendgrid', value: json_encode(['status' => 0]));
        $seller = $this->seller();

        $this->postJson(self::ENDPOINT, ['identity' => $seller->email])
            ->assertStatus(503)
            ->assertJsonPath('identical_code', 'otp_send_failed_503');

        $this->assertFalse(PasswordReset::query()->where(['identity' => $seller->email, 'user_type' => UserType::SELLER])->exists());
    }

    public function test_the_email_channel_answers_503_for_a_vendor_without_an_email(): void
    {
        $this->putSetting(type: 'vendor_forgot_password_method', value: 'email');
        $seller = $this->seller();
        $seller->forceFill(['email' => null])->save();

        $this->postJson(self::ENDPOINT, ['identity' => $seller->phone])
            ->assertStatus(503)
            ->assertJsonPath('identical_code', 'account_email_missing_503');
    }

    public function test_the_phone_channel_still_sends_an_sms_even_when_the_identity_is_an_email(): void
    {
        $this->putSetting(type: 'vendor_forgot_password_method', value: 'phone');
        $seller = $this->seller();
        Event::fake([PasswordResetEvent::class, OtpSmsEvent::class]);

        $this->postJson(self::ENDPOINT, ['identity' => $seller->email])
            ->assertOk()
            ->assertJsonPath('identical_code', 'otp_sent_200')
            ->assertJsonPath('content.channel', 'phone');

        Event::assertDispatched(OtpSmsEvent::class, fn (OtpSmsEvent $event): bool => $event->phone === $seller->phone);
        Event::assertNotDispatched(PasswordResetEvent::class);
    }

    private function putSetting(string $type, mixed $value): void
    {
        app(BusinessSettingService::class)->updateOrInsert(params: ['type' => $type], data: ['value' => $value]);
    }

    private function seller(): Seller
    {
        return Seller::query()->forceCreate([
            'f_name' => 'Reset',
            'l_name' => 'Seller',
            'phone' => '+8801'.random_int(100000000, 999999999),
            'email' => Str::random(8).'@example.test',
            'password' => Hash::make('Old@pass123'),
            'status' => 'approved',
        ]);
    }
}

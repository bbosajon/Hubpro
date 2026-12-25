<?php

namespace Tests\Feature\Api\V6;

use App\Models\PhoneOrEmailVerification;
use App\Models\User;
use App\Services\New\LoginSetupService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\ApiTestData;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CustomerIdentityVerificationTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const EMAIL = 'identity-verification-customer@example.test';

    private const PHONE = '+8801900000177';

    private const OTP = '482913';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_signed_in_customer_can_verify_their_own_unverified_email(): void
    {
        $customer = $this->customerWith(email: self::EMAIL, phone: self::PHONE);
        $this->storeOtp(identity: self::EMAIL);

        $this->verify(customer: $customer, type: LoginSetupService::CHANNEL_EMAIL, identity: self::EMAIL)
            ->assertOk()
            ->assertJsonPath('identical_code', 'email_verified_200');

        $this->assertSame(1, (int) $customer->fresh()->is_email_verified);
    }

    public function test_signed_in_customer_can_verify_their_own_unverified_phone(): void
    {
        $customer = $this->customerWith(email: self::EMAIL, phone: self::PHONE);
        $this->storeOtp(identity: self::PHONE);

        $this->verify(customer: $customer, type: LoginSetupService::CHANNEL_PHONE, identity: self::PHONE)
            ->assertOk()
            ->assertJsonPath('identical_code', 'phone_verified_200');

        $this->assertSame(1, (int) $customer->fresh()->is_phone_verified);
    }

    public function test_customer_cannot_verify_an_email_that_belongs_to_another_account(): void
    {
        $customer = $this->customerWith(email: self::EMAIL, phone: self::PHONE);
        $otherCustomer = $this->requireFixture(User::where('id', '>', $customer->id)->orderBy('id')->first(), 'second customer');
        $this->storeOtp(identity: (string) $otherCustomer->email);

        $this->verify(customer: $customer, type: LoginSetupService::CHANNEL_EMAIL, identity: (string) $otherCustomer->email)
            ->assertUnprocessable();

        $this->assertSame(self::EMAIL, $customer->fresh()->email);
    }

    private function customerWith(string $email, string $phone): User
    {
        $customer = $this->requireFixture(ApiTestData::customer(), 'customer');
        $customer->forceFill([
            'email' => $email,
            'phone' => $phone,
            'is_email_verified' => 0,
            'is_phone_verified' => 0,
        ])->save();

        return $customer;
    }

    private function storeOtp(string $identity): void
    {
        PhoneOrEmailVerification::query()->where('phone_or_email', $identity)->delete();
        PhoneOrEmailVerification::query()->create(['phone_or_email' => $identity, 'token' => self::OTP]);
    }

    private function verify(User $customer, string $type, string $identity): TestResponse
    {
        return $this->postJson('/api/v6/auth/identity/verify', [
            'type' => $type,
            'identity' => $identity,
            'otp' => self::OTP,
        ], $this->actingAsCustomer($customer));
    }
}

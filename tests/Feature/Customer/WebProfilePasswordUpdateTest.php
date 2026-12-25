<?php

namespace Tests\Feature\Customer;

use App\Models\User;
use Devrabiul\ToastMagic\ToastMagic;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class WebProfilePasswordUpdateTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const OLD_PASSWORD = 'OldPass#2026';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[Test]
    public function a_password_shorter_than_the_minimum_is_refused_with_a_translated_error_and_no_success_toast(): void
    {
        $customer = $this->customer();

        $this->updateProfile(customer: $customer, password: '12345')
            ->assertRedirect(route('user-account'))
            ->assertSessionHasErrors(['password' => translate('Password must be at least 8 characters')]);

        $this->assertNotContains(translate('Updated successfully'), collect(session(ToastMagic::SESSION_KEY, []))->pluck('message')->all());
        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $customer->refresh()->password));
    }

    #[Test]
    public function a_password_that_differs_from_its_confirmation_is_refused_and_not_saved(): void
    {
        $customer = $this->customer();

        $this->updateProfile(customer: $customer, password: 'NewPass#2026', confirmPassword: 'Other#20260')
            ->assertRedirect(route('user-account'))
            ->assertSessionHasErrors(['password' => translate('Password must match the confirm password')]);

        $this->assertNotContains(translate('Updated successfully'), collect(session(ToastMagic::SESSION_KEY, []))->pluck('message')->all());
        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $customer->refresh()->password));
    }

    #[Test]
    public function a_password_of_the_minimum_length_is_saved(): void
    {
        $customer = $this->customer();

        $this->updateProfile(customer: $customer, password: '12345678')->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check('12345678', $customer->refresh()->password));
    }

    #[Test]
    public function an_empty_password_keeps_the_current_one(): void
    {
        $customer = $this->customer();

        $this->updateProfile(customer: $customer, password: '')->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check(self::OLD_PASSWORD, $customer->refresh()->password));
    }

    private function updateProfile(User $customer, string $password, ?string $confirmPassword = null): TestResponse
    {
        return $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->from(route('user-account'))
            ->post(route('user-update'), [
                'f_name' => 'Profile',
                'l_name' => 'Customer',
                'phone' => $customer->phone,
                'email' => $customer->email,
                'password' => $password,
                'confirm_password' => $confirmPassword ?? $password,
            ]);
    }

    private function customer(): User
    {
        return User::query()->create([
            'f_name' => 'Profile',
            'l_name' => 'Customer',
            'phone' => '0170000'.random_int(1000, 9999),
            'email' => 'web-profile-password-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt(self::OLD_PASSWORD),
            'is_active' => 1,
        ]);
    }
}

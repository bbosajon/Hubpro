<?php

namespace Tests\Feature\Builder;

use App\Builder\CustomerAuthProvider;
use App\Builder\LocationProvider;
use App\Models\ShippingAddress;
use App\Models\User;
use App\Services\New\Auth\VerificationService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Builder\app\Services\StorefrontContext;
use Tests\TestCase;

class BuilderSuspendedCustomerAndAddressScopeTest extends TestCase
{
    use DatabaseTransactions;

    private const CODE = '552233';

    private const SUSPENDED_MESSAGE = 'Your account is suspended';

    protected function setUp(): void
    {
        parent::setUp();

        session(['local' => 'en']);
    }

    public function test_a_login_otp_does_not_sign_in_a_suspended_customer_or_touch_the_account(): void
    {
        $customer = $this->customer(isActive: 0, attributes: ['login_medium' => 'manual', 'is_phone_verified' => 0]);
        app(VerificationService::class)->updateOrCreateToken(identity: $customer->phone, token: self::CODE);

        $this->assertSuspendedRefusal(fn () => app(CustomerAuthProvider::class)->loginWithOtp(phone: $customer->phone, otp: self::CODE));

        $customer->refresh();
        $this->assertSame('manual', $customer->login_medium);
        $this->assertSame(0, (int) $customer->is_phone_verified);
    }

    public function test_verifying_a_contact_does_not_sign_in_a_suspended_customer(): void
    {
        $customer = $this->customer(isActive: 0, attributes: ['is_email_verified' => 0]);
        app(VerificationService::class)->updateOrCreateToken(identity: $customer->email, token: self::CODE);

        $this->assertSuspendedRefusal(fn () => app(CustomerAuthProvider::class)->verifyContact(type: 'email', value: $customer->email, otp: self::CODE));

        $this->assertSame(0, (int) $customer->refresh()->is_email_verified);
    }

    public function test_completing_a_pending_profile_does_not_sign_in_a_suspended_customer(): void
    {
        $customer = $this->customer(isActive: 0, attributes: ['f_name' => '']);
        session(['pending_profile_user_id' => $customer->id]);

        $this->assertSuspendedRefusal(fn () => app(CustomerAuthProvider::class)->completeProfile(data: ['name' => 'New Name']));

        $this->assertSame('', (string) $customer->refresh()->f_name);
    }

    public function test_a_customer_suspended_after_signing_in_is_signed_out(): void
    {
        $customer = $this->customer(isActive: 1);
        Auth::guard('customer')->login($customer);
        $provider = app(CustomerAuthProvider::class);

        $this->assertSame((int) $customer->id, $provider->current()?->id);

        $customer->forceFill(['is_active' => 0])->save();
        Auth::guard('customer')->setUser($customer->refresh());

        $this->assertNull($provider->current());
        $this->assertGuest('customer');
    }

    public function test_an_active_customer_still_signs_in_with_a_login_otp(): void
    {
        $customer = $this->customer(isActive: 1);
        app(VerificationService::class)->updateOrCreateToken(identity: $customer->phone, token: self::CODE);

        app(CustomerAuthProvider::class)->loginWithOtp(phone: $customer->phone, otp: self::CODE);

        $this->assertAuthenticatedAs($customer, 'customer');
    }

    public function test_a_customer_cannot_select_update_or_delete_a_guest_address_sharing_their_id(): void
    {
        $customer = $this->customer(isActive: 1);
        $guestAddress = $this->address(customerId: (int) $customer->id, isGuest: true);
        $ownAddress = $this->address(customerId: (int) $customer->id, isGuest: false);
        app(StorefrontContext::class)->setShopper(userId: (int) $customer->id, guestId: null);
        $locationProvider = app(LocationProvider::class);

        $attempts = [
            fn () => $locationProvider->setCurrent(lat: 0, lng: 0, address: '', addressId: (int) $guestAddress->id),
            fn () => $locationProvider->updateAddress(addressId: (int) $guestAddress->id, payload: ['address' => 'Taken over']),
            fn () => $locationProvider->deleteAddress(addressId: (int) $guestAddress->id),
        ];

        foreach ($attempts as $attempt) {
            try {
                $attempt();
                $this->fail('A guest address sharing the customer id was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('address_id', $exception->errors());
            }
        }

        $this->assertSame('Guest street', $guestAddress->refresh()->address);
        $this->assertSame((int) $ownAddress->id, $locationProvider->setCurrent(lat: 0, lng: 0, address: '', addressId: (int) $ownAddress->id)['id']);
    }

    private function assertSuspendedRefusal(callable $signIn): void
    {
        try {
            $signIn();
            $this->fail('A suspended customer was signed in through the Builder storefront.');
        } catch (ValidationException $exception) {
            $this->assertContains(self::SUSPENDED_MESSAGE, collect($exception->errors())->flatten()->all());
        }

        $this->assertGuest('customer');
    }

    private function address(int $customerId, bool $isGuest): ShippingAddress
    {
        return ShippingAddress::query()->create([
            'customer_id' => $customerId,
            'is_guest' => $isGuest,
            'contact_person_name' => 'Builder address',
            'address_type' => 'home',
            'address' => $isGuest ? 'Guest street' : 'Own street',
            'city' => 'City',
            'zip' => '1000',
            'phone' => '+10000000000',
            'country' => 'United States',
        ]);
    }

    private function customer(int $isActive, array $attributes = []): User
    {
        return User::query()->forceCreate([
            'name' => 'Builder Suspended',
            'f_name' => 'Builder',
            'l_name' => 'Suspended',
            'email' => 'builder-suspended-'.Str::lower(Str::random(8)).'@example.test',
            'phone' => '+1700953'.random_int(1000, 9999),
            'password' => Hash::make('builder-pass-1'),
            'is_active' => $isActive,
            'is_phone_verified' => 1,
            'is_email_verified' => 1,
            ...$attributes,
        ]);
    }
}

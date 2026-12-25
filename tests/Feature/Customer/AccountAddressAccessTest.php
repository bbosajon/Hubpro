<?php

namespace Tests\Feature\Customer;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\ShippingAddress;
use App\Models\User;
use App\Services\New\BusinessSettingService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Devrabiul\ToastMagic\ToastMagic;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class AccountAddressAccessTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private User $owner;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->turnOffDeliveryRestrictions();

        $this->owner = $this->createCustomer();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        RequestMemo::flush();

        parent::tearDown();
    }

    public function test_a_signed_out_visitor_is_sent_to_login_and_no_address_is_saved(): void
    {
        $contactName = 'Signed out '.Str::random(8);

        $this->post(route('address-store'), $this->addressPayload(name: $contactName))
            ->assertRedirect(route('customer.auth.login'));

        $this->assertDatabaseMissing('shipping_addresses', ['contact_person_name' => $contactName]);
    }

    public function test_a_signed_in_customer_saves_the_address_to_their_own_account(): void
    {
        $contactName = 'Owner '.Str::random(8);

        $this->actingAs($this->owner, 'customer')
            ->post(route('address-store'), $this->addressPayload(name: $contactName))
            ->assertRedirect();

        $this->assertDatabaseHas('shipping_addresses', ['contact_person_name' => $contactName, 'customer_id' => $this->owner->id]);
    }

    public function test_guest_checkout_address_selection_stays_open_to_guests(): void
    {
        $this->assertNotContains('customer', Route::getRoutes()->getByName('customer.choose-shipping-address')->gatherMiddleware());
        $this->assertNotContains('customer', Route::getRoutes()->getByName('customer.choose-shipping-address-other')->gatherMiddleware());
    }

    public function test_updating_another_customers_address_changes_nothing_and_shows_an_error(): void
    {
        $address = $this->createAddress(customer: $this->owner);

        $this->actingAs($this->createCustomer(), 'customer')
            ->post(route('address-update'), ['id' => $address->id] + $this->addressPayload(name: 'Taken over'))
            ->assertRedirect();

        $this->assertSame('Address owner', $address->refresh()->contact_person_name);
        $this->assertToast(type: 'error', message: translate('Address not found'));
    }

    public function test_the_owner_updates_the_address_with_a_success_toast(): void
    {
        $address = $this->createAddress(customer: $this->owner);

        $this->actingAs($this->owner, 'customer')
            ->post(route('address-update'), ['id' => $address->id] + $this->addressPayload(name: 'Renamed owner'))
            ->assertRedirect();

        $this->assertSame('Renamed owner', $address->refresh()->contact_person_name);
        $this->assertToast(type: 'success', message: translate(':item updated successfully', ['item' => translate('Address')]));
    }

    public function test_deleting_another_customers_address_keeps_it_and_shows_an_error(): void
    {
        $address = $this->createAddress(customer: $this->owner);

        $this->actingAs($this->createCustomer(), 'customer')
            ->post(route('address-delete'), ['id' => $address->id])
            ->assertRedirect();

        $this->assertNotNull(ShippingAddress::query()->find($address->id));
        $this->assertToast(type: 'error', message: translate('Address not found'));
    }

    public function test_the_owner_deletes_the_address_with_a_success_toast(): void
    {
        $address = $this->createAddress(customer: $this->owner);

        $this->actingAs($this->owner, 'customer')
            ->post(route('address-delete'), ['id' => $address->id])
            ->assertRedirect();

        $this->assertNull(ShippingAddress::query()->find($address->id));
        $this->assertToast(type: 'success', message: translate('Address deleted successfully'));
    }

    public function test_the_address_book_and_profile_leave_out_a_guest_address_sharing_the_customer_id(): void
    {
        $ownAddress = $this->createAddress(customer: $this->owner);
        $guestAddress = $this->createAddress(customer: $this->owner);
        $guestAddress->forceFill(['is_guest' => true])->save();
        $this->bootActiveTheme();

        foreach (['account-address' => 'shippingAddresses', 'user-profile' => 'addresses'] as $routeName => $viewKey) {
            $listedIds = $this->actingAs($this->owner, 'customer')
                ->get(route($routeName))
                ->assertOk()
                ->viewData($viewKey)
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            $this->assertContains((int) $ownAddress->id, $listedIds, $routeName);
            $this->assertNotContains((int) $guestAddress->id, $listedIds, $routeName);
        }
    }

    private function bootActiveTheme(): void
    {
        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include base_path('resources/themes/'.config('app.theme').'/file_names.php'));
        }

        $this->app['view']->addLocation(base_path('resources/themes/'.config('app.theme')));
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    private function assertToast(string $type, string $message): void
    {
        $toasts = collect(session(ToastMagic::SESSION_KEY, []))
            ->map(fn (array $toast): array => [$toast['type'], $toast['message']])
            ->all();

        $this->assertContains([$type, $message], $toasts);
    }

    private function addressPayload(string $name): array
    {
        return [
            'name' => $name,
            'address_type' => 'home',
            'address' => 'Street 1',
            'city' => 'City',
            'zip' => '1000',
            'country' => 'United States',
            'phone' => '+12025550123',
        ];
    }

    private function createAddress(User $customer): ShippingAddress
    {
        return ShippingAddress::query()->create([
            'customer_id' => $customer->id,
            'is_guest' => false,
            'contact_person_name' => 'Address owner',
            'address_type' => 'home',
            'address' => 'Street 1',
            'city' => 'City',
            'zip' => '1000',
            'phone' => '+10000000000',
            'country' => 'United States',
        ]);
    }

    private function createCustomer(): User
    {
        return User::query()->forceCreate([
            'name' => 'Address Access',
            'f_name' => 'Address',
            'l_name' => 'Access',
            'email' => Str::random(12).'@example.test',
            'phone' => '+1'.random_int(2000000000, 9999999999),
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
        ]);
    }

    private function turnOffDeliveryRestrictions(): void
    {
        $businessSettingService = app(BusinessSettingService::class);

        foreach (['delivery_country_restriction', 'delivery_zip_code_area_restriction'] as $type) {
            $businessSettingService->updateOrInsert(params: ['type' => $type], data: ['value' => 0]);
        }

        $this->app['cache']->flush();
        RequestMemo::flush();
    }
}

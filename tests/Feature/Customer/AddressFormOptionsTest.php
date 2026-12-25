<?php

namespace Tests\Feature\Customer;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\ShippingAddress;
use App\Models\User;
use App\Services\New\BusinessSettingService;
use App\Services\New\ShippingAddressService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Modules\Wholesale\app\Utils\CheckoutViewSections;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class AddressFormOptionsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ADDRESS_TYPE_FORMS = [
        'resources/themes/default/web-views/users-profile/account-address.blade.php',
        'resources/themes/default/web-views/users-profile/account-address-edit.blade.php',
        'resources/themes/default/web-views/checkout/shipping.blade.php',
        'resources/themes/theme_aster/theme-views/users-profile/profile/account-address-add.blade.php',
        'resources/themes/theme_aster/theme-views/users-profile/profile/account-address-edit.blade.php',
        'resources/themes/theme_aster/theme-views/checkout/shipping.blade.php',
        'Modules/Wholesale/resources/views/themes/default/orders/partials/checkout/address-form.blade.php',
        'Modules/Wholesale/resources/views/themes/theme_aster/orders/partials/checkout/address-form.blade.php',
    ];

    private const PROFILE_ADDRESS_FORMS = [
        'resources/themes/default/web-views/users-profile/account-address.blade.php',
        'resources/themes/default/web-views/users-profile/account-address-edit.blade.php',
        'resources/themes/theme_aster/theme-views/users-profile/profile/account-address-add.blade.php',
        'resources/themes/theme_aster/theme-views/users-profile/profile/account-address-edit.blade.php',
    ];

    private const ADDRESS_TYPE_TITLE = 'Address Type';

    private const ADDRESS_USAGE_TITLE = 'Use this address for';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);

        $businessSettingService = $this->app->make(BusinessSettingService::class);

        foreach (['delivery_country_restriction', 'delivery_zip_code_area_restriction'] as $type) {
            $businessSettingService->updateOrInsert(params: ['type' => $type], data: ['value' => 0]);
        }

        $this->app['cache']->flush();
        RequestMemo::flush();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        RequestMemo::flush();

        parent::tearDown();
    }

    public function test_the_address_type_options_are_the_validated_vocabulary_in_one_order(): void
    {
        $this->withSession(['local' => 'en']);

        $this->assertSame(ShippingAddressService::addressTypes(), array_keys(ShippingAddressService::getAddressTypeOptions()));
        $this->assertSame([ShippingAddressService::TYPE_HOME, ShippingAddressService::TYPE_OFFICE, ShippingAddressService::TYPE_OTHER], ShippingAddressService::addressTypes());
        $this->assertSame([ShippingAddressService::USAGE_SHIPPING, ShippingAddressService::USAGE_BILLING], array_keys(ShippingAddressService::getAddressUsageOptions()));
    }

    public function test_a_stored_type_outside_the_options_preselects_other(): void
    {
        $this->assertSame(ShippingAddressService::TYPE_HOME, ShippingAddressService::resolveAddressTypeOption(addressType: 'Home'));
        $this->assertSame(ShippingAddressService::TYPE_OFFICE, ShippingAddressService::resolveAddressTypeOption(addressType: 'office'));
        $this->assertSame(ShippingAddressService::TYPE_OTHER, ShippingAddressService::resolveAddressTypeOption(addressType: ShippingAddressService::TYPE_PERMANENT));
        $this->assertSame(ShippingAddressService::TYPE_OTHER, ShippingAddressService::resolveAddressTypeOption(addressType: ShippingAddressService::TYPE_OTHERS));
        $this->assertSame(ShippingAddressService::TYPE_OTHER, ShippingAddressService::resolveAddressTypeOption(addressType: null));
    }

    public function test_the_wholesale_checkout_reads_the_same_options_and_labels(): void
    {
        $this->withSession(['local' => 'en']);
        session(['local' => 'en']);
        RequestMemo::flush();

        $address = new ShippingAddress;
        $address->forceFill(['address_type' => 'Home', 'contact_person_name' => 'Wholesale fixture']);

        $this->assertSame(ShippingAddressService::TYPE_HOME, CheckoutViewSections::formatAddressFields(address: $address)['address_type']);
        $this->assertSame('Permanent', CheckoutViewSections::formatAddressTypeLabel(addressType: ShippingAddressService::TYPE_PERMANENT));
        $this->assertSame(ShippingAddressService::getAddressTypeOptions(), CheckoutViewSections::formatAddressFormData(addressFormOptions: [
            'is_country_restricted' => false,
            'delivery_country_codes' => [],
            'zip_codes' => [],
            'is_zip_restricted' => false,
            'is_billing_input_by_customer' => false,
            'default_location' => null,
            'map_api_key' => null,
        ])['addressTypeOptions']);
    }

    public function test_every_address_form_titles_the_home_office_choice_address_type_and_lists_the_shared_options(): void
    {
        foreach (self::ADDRESS_TYPE_FORMS as $path) {
            $source = (string) file_get_contents(base_path($path));

            $this->assertStringContainsString("translate('".self::ADDRESS_TYPE_TITLE."')", $source, $path);
            $this->assertStringContainsString('@foreach($addressTypeOptions as $addressTypeValue => $addressTypeLabel)', $source, $path);
            $this->assertStringNotContainsString('value="permanent"', $source, $path);
            $this->assertStringNotContainsString("translate('Permanent')", $source, $path);
            $this->assertStringNotContainsString("translate('Choose label')", $source, $path);
            $this->assertStringNotContainsString("translate('Choose address type')", $source, $path);
        }

        foreach (self::PROFILE_ADDRESS_FORMS as $path) {
            $source = (string) file_get_contents(base_path($path));

            $this->assertStringContainsString("translate('".self::ADDRESS_USAGE_TITLE."')", $source, $path);
            $this->assertStringContainsString('@foreach($addressUsageOptions as $addressUsageValue => $addressUsageLabel)', $source, $path);
        }
    }

    public function test_the_profile_form_accepts_only_the_listed_address_types(): void
    {
        $customer = $this->createCustomer();

        foreach (ShippingAddressService::addressTypes() as $addressType) {
            $contactName = 'Type '.$addressType.' '.Str::random(6);

            $this->actingAs($customer, 'customer')
                ->withSession(['local' => 'en'])
                ->post(route('address-store'), $this->addressPayload(name: $contactName, addressType: $addressType))
                ->assertSessionHasNoErrors();

            $this->assertDatabaseHas('shipping_addresses', ['contact_person_name' => $contactName, 'address_type' => $addressType, 'is_billing' => ShippingAddressService::USAGE_SHIPPING]);
        }

        $refusedName = 'Refused '.Str::random(6);

        $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->post(route('address-store'), $this->addressPayload(name: $refusedName, addressType: ShippingAddressService::TYPE_PERMANENT))
            ->assertSessionHasErrors(['address_type' => translate('Choose a valid address type')]);

        $this->assertDatabaseMissing('shipping_addresses', ['contact_person_name' => $refusedName]);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_default_theme_profile_forms_render_the_shared_options(): void
    {
        $this->bootTheme(theme: 'default');
        $customer = $this->createCustomer();
        $legacyAddress = $this->createAddress(customer: $customer, addressType: ShippingAddressService::TYPE_PERMANENT, isBilling: 1);

        $book = $this->actingAs($customer, 'customer')->withSession(['local' => 'en'])->get(route('account-address'))->assertOk();
        $this->assertSeeOptionsInOrder(html: $book->getContent());
        $this->assertCheckedRadio(html: $book->getContent(), name: 'address_type', value: ShippingAddressService::TYPE_HOME);
        $this->assertCheckedRadio(html: $book->getContent(), name: 'is_billing', value: (string) ShippingAddressService::USAGE_SHIPPING);
        $book->assertSeeInOrder(['Permanent', '(Billing address)'], escape: false);

        $edit = $this->actingAs($customer, 'customer')->withSession(['local' => 'en'])->get(route('address-edit', ['id' => $legacyAddress->id]))->assertOk();
        $this->assertSeeOptionsInOrder(html: $edit->getContent());
        $this->assertCheckedRadio(html: $edit->getContent(), name: 'address_type', value: ShippingAddressService::TYPE_OTHER);
        $this->assertCheckedRadio(html: $edit->getContent(), name: 'is_billing', value: (string) ShippingAddressService::USAGE_BILLING);

        $this->actingAs($customer, 'customer')->withSession(['local' => 'en'])->get(route('user-profile'))
            ->assertOk()
            ->assertSeeInOrder(['Permanent', '(Billing address)'], escape: false);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_the_aster_theme_profile_forms_render_the_shared_options(): void
    {
        $this->bootTheme(theme: 'theme_aster');
        $customer = $this->createCustomer();
        $capitalisedAddress = $this->createAddress(customer: $customer, addressType: 'Home', isBilling: 0);

        $add = $this->actingAs($customer, 'customer')->withSession(['local' => 'en'])->get(route('account-address-add'))->assertOk();
        $this->assertSeeOptionsInOrder(html: $add->getContent());
        $this->assertCheckedRadio(html: $add->getContent(), name: 'address_type', value: ShippingAddressService::TYPE_HOME);
        $this->assertCheckedRadio(html: $add->getContent(), name: 'is_billing', value: (string) ShippingAddressService::USAGE_SHIPPING);

        $edit = $this->actingAs($customer, 'customer')->withSession(['local' => 'en'])->get(route('address-edit', ['id' => $capitalisedAddress->id]))->assertOk();
        $this->assertSeeOptionsInOrder(html: $edit->getContent());
        $this->assertCheckedRadio(html: $edit->getContent(), name: 'address_type', value: ShippingAddressService::TYPE_HOME);
        $this->assertCheckedRadio(html: $edit->getContent(), name: 'is_billing', value: (string) ShippingAddressService::USAGE_SHIPPING);

        $this->actingAs($customer, 'customer')->withSession(['local' => 'en'])->get(route('account-address'))
            ->assertOk()
            ->assertSeeInOrder(['Home', '(Shipping address)'], escape: false);
    }

    private function assertSeeOptionsInOrder(string $html): void
    {
        $this->assertStringContainsString(self::ADDRESS_TYPE_TITLE, $html);
        $this->assertStringContainsString(self::ADDRESS_USAGE_TITLE, $html);
        $this->assertStringNotContainsString('value="permanent"', $html);

        $typeValues = $this->radioValues(html: $html, name: 'address_type');
        $this->assertSame(ShippingAddressService::addressTypes(), $typeValues);

        $usageValues = $this->radioValues(html: $html, name: 'is_billing');
        $this->assertSame(['0', '1'], $usageValues);

        $this->assertMatchesRegularExpression('#'.self::ADDRESS_TYPE_TITLE.'.*?Home.*?Office.*?Other#s', $html);
        $this->assertMatchesRegularExpression('#'.self::ADDRESS_USAGE_TITLE.'.*?Shipping address.*?Billing address#s', $html);
    }

    /** @return array<int, string> */
    private function radioValues(string $html, string $name): array
    {
        preg_match_all('#<input[^>]*name="'.$name.'"[^>]*value="([^"]*)"#', $html, $matches);

        return $matches[1];
    }

    private function assertCheckedRadio(string $html, string $name, string $value): void
    {
        preg_match_all('#<input[^>]*name="'.$name.'"[^>]*value="([^"]*)"[^>]*\bchecked\b#', $html, $matches);

        $this->assertSame([$value], $matches[1], $name);
    }

    private function bootTheme(string $theme): void
    {
        $themePath = base_path('resources/themes/'.$theme);

        config(['app.theme' => $theme]);

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    private function addressPayload(string $name, string $addressType): array
    {
        return [
            'name' => $name,
            'address_type' => $addressType,
            'is_billing' => ShippingAddressService::USAGE_SHIPPING,
            'address' => 'Street 1',
            'city' => 'City',
            'zip' => '1000',
            'country' => 'United States',
            'phone' => '+12025550123',
        ];
    }

    private function createAddress(User $customer, string $addressType, int $isBilling): ShippingAddress
    {
        $address = new ShippingAddress;
        $address->forceFill([
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'contact_person_name' => 'Address form fixture',
            'address_type' => $addressType,
            'address' => 'Street 1',
            'city' => 'City',
            'zip' => '1000',
            'country' => 'United States',
            'phone' => '+12025550123',
            'is_billing' => $isBilling,
            'is_saved' => 1,
        ])->save();

        return $address;
    }

    private function createCustomer(): User
    {
        return User::query()->forceCreate([
            'name' => 'Address form customer',
            'f_name' => 'Address',
            'l_name' => 'Customer',
            'email' => 'address-form-'.Str::random(10).'@example.test',
            'phone' => '+1202'.random_int(1000000, 9999999),
            'password' => bcrypt('password'),
            'is_active' => 1,
        ]);
    }
}

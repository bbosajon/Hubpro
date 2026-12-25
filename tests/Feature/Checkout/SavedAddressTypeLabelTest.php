<?php

namespace Tests\Feature\Checkout;

use App\Http\Controllers\Web\v6\CheckoutController;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\ShippingAddress;
use App\Models\User;
use App\Services\New\CartService;
use App\Services\New\ShippingAddressService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Mockery;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class SavedAddressTypeLabelTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const DEFAULT_THEME = 'default';

    private const DEFAULT_SAVED_ADDRESSES_VIEW = 'web-views.checkout.partials._saved-addresses';

    private const CHECKOUT_SHIPPING_VIEWS = [
        'resources/themes/default/web-views/checkout/shipping.blade.php',
        'resources/themes/theme_aster/theme-views/checkout/shipping.blade.php',
    ];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_saved_checkout_addresses_show_the_translated_address_type_instead_of_the_stored_key(): void
    {
        $this->bootActiveTheme();

        $customer = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        ShippingAddress::query()->where('customer_id', $customer->id)->where('is_guest', 0)->delete();
        $address = new ShippingAddress;
        $address->forceFill([
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'contact_person_name' => 'Address label fixture',
            'address_type' => ShippingAddressService::TYPE_PERMANENT,
            'address' => 'Road 1',
            'city' => 'Dhaka',
            'zip' => '1200',
            'country' => 'Bangladesh',
            'phone' => '01700000000',
            'is_billing' => 0,
            'is_saved' => 1,
        ])->save();

        $cartService = Mockery::mock(CartService::class)->makePartial();
        $cartService->shouldReceive('withoutPersistingRefresh')->andReturn(['status' => CartService::STATUS_SUCCESS, 'physical_product_view' => true]);
        $this->app->instance(CartService::class, $cartService);

        $this->actingAs($customer, 'customer');
        session(['local' => 'en']);
        RequestMemo::flush();

        $view = $this->app->make(CheckoutController::class)->details(request: Request::create(uri: route('checkout-details')));
        $addresses = $view->getData()['shipping_addresses'];

        $this->assertSame('Permanent', $addresses->first()->address_type_label);
        $this->assertSame(ShippingAddressService::TYPE_OTHER, $addresses->first()->address_type_option);
        $this->assertSame(ShippingAddressService::getAddressTypeOptions(), $view->getData()['addressTypeOptions']);
        $this->assertSame(ShippingAddressService::TYPE_HOME, $view->getData()['defaultAddressType']);

        foreach (self::CHECKOUT_SHIPPING_VIEWS as $path) {
            $source = (string) file_get_contents(base_path($path));
            preg_match_all('#<label[^>]*>\s*\{\{ translate\(\'([^\']+)\'\)\s*\}\}</label>\s*<select[^>]*name="(?:billing_)?address_type".*?</select>#s', $source, $fields);

            $this->assertSame(['Address Type', 'Address Type'], $fields[1], $path);

            foreach ($fields[0] as $field) {
                $html = Blade::render($field, $view->getData());
                preg_match_all('#<option value="([^"]*)"([^>]*)>\s*([^<]*?)\s*</option>#', $html, $options);

                $this->assertSame(ShippingAddressService::addressTypes(), $options[1], $path);
                $this->assertSame(['Home', 'Office', 'Other'], $options[3], $path);
                $this->assertSame(['selected', '', ''], array_map(trim(...), $options[2]), $path);
            }
        }

        $this->useTheme(theme: self::DEFAULT_THEME);
        $html = view(self::DEFAULT_SAVED_ADDRESSES_VIEW, [
            'addresses' => $addresses,
            'itemClass' => 'shipping-saved-address',
            'itemIdPrefix' => 'sh-',
            'methodField' => 'shipping_method_id',
        ])->render();

        $this->assertMatchesRegularExpression('#co-saved__type">\s*Permanent\s*<#', $html);
        $this->assertDoesNotMatchRegularExpression('#co-saved__type">\s*permanent\s*<#', $html);
    }

    private function bootActiveTheme(): void
    {
        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include base_path('resources/themes/'.config('app.theme').'/file_names.php'));
        }

        $this->app['view']->addLocation(base_path('resources/themes/'.config('app.theme')));

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    private function useTheme(string $theme): void
    {
        config(['app.theme' => $theme]);
        $this->app['view']->addLocation(base_path('resources/themes/'.$theme));
    }
}

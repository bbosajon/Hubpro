<?php

namespace Tests\Feature\Order;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Order;
use App\Models\User;
use App\Services\New\OrderService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Modules\Courier\app\Enums\ShipmentStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CustomerDeliveryPartnerInfoTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();

        $this->rememberLanguageFiles();
        $this->bootActiveTheme();
        $this->bootStorefrontViewData();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public static function themePartials(): array
    {
        return [
            'default' => ['resources/themes/default/web-views/partials/_delivery-partner-info.blade.php'],
            'theme_aster' => ['resources/themes/theme_aster/theme-views/partials/_delivery-partner-info.blade.php'],
        ];
    }

    #[DataProvider('themePartials')]
    public function test_each_theme_shows_the_courier_status_label_and_tracking_link(string $partial): void
    {
        $trackingUrl = 'https://courier.example.test/track/TRK-1';
        $html = $this->renderPartial(partial: $partial, tracking: [
            'delivery_partner' => 'Steadfast',
            'tracking_number' => 'TRK-1',
            'shipment_status' => ShipmentStatus::PartialDelivered->value,
            'shipment_status_label' => ShipmentStatus::PartialDelivered->translatedLabel(),
            'tracking_url' => $trackingUrl,
            'instruction' => $this->courierNote(),
        ]);

        $this->assertStringContainsString('Steadfast', $html);
        $this->assertStringContainsString('TRK-1', $html);
        $this->assertStringContainsString(e(translate('Partially delivered')), $html);
        $this->assertStringContainsString('href="'.$trackingUrl.'"', $html);
        $this->assertStringContainsString(e($this->courierNote()), $html);
    }

    #[DataProvider('themePartials')]
    public function test_each_tracking_page_hides_the_partial_link_and_keeps_its_own_button(string $partial): void
    {
        $html = view()->file(base_path($partial), [
            'deliveryPartnerTracking' => ['delivery_partner' => 'Steadfast', 'tracking_number' => null, 'shipment_status' => null, 'shipment_status_label' => null, 'tracking_url' => 'https://courier.example.test/track/TRK-1', 'instruction' => $this->courierNote()],
            'showTrackingLink' => false,
        ])->render();

        $this->assertStringNotContainsString('https://courier.example.test/track/TRK-1', $html);
    }

    public function test_both_tracking_pages_and_delivery_tabs_render_the_one_partial_per_theme(): void
    {
        foreach ([
            'resources/themes/default/web-views/order/tracking.blade.php' => "@include('web-views.partials._delivery-partner-info'",
            'resources/themes/default/web-views/users-profile/account-details/delivery-man-info.blade.php' => "@include('web-views.partials._delivery-partner-info'",
            'resources/themes/theme_aster/theme-views/order/tracking.blade.php' => "@include('theme-views.partials._delivery-partner-info'",
            'resources/themes/theme_aster/theme-views/users-profile/account-order-details/delivery-man-info.blade.php' => "@include('theme-views.partials._delivery-partner-info'",
        ] as $path => $include) {
            $source = file_get_contents(base_path($path));

            $this->assertStringContainsString($include, $source, $path);
            $this->assertStringNotContainsString("translate(\$deliveryPartnerTracking['shipment_status_label'])", $source, $path);
        }
    }

    public function test_the_tracking_helper_note_has_no_doubled_full_stops(): void
    {
        $order = new Order;
        $order->forceFill(['id' => 0, 'delivery_service_name' => 'Steadfast', 'third_party_delivery_tracking_id' => 'TRK-1']);

        $tracking = deliveryPartnerTrackingInfo(order: $order);

        $this->assertSame($this->courierNote(), $tracking['instruction']);
        $this->assertStringNotContainsString('..', $tracking['instruction']);
    }

    public function test_every_courier_status_has_a_translated_label_in_every_language(): void
    {
        foreach (ShipmentStatus::cases() as $status) {
            $this->assertNotSame('', $status->translatedLabel(), $status->value);
        }

        $keys = ['Pickup requested', 'Picked up', 'In transit', 'At hub', 'Out for delivery', 'Partially delivered', 'Return initiated', 'On hold', 'Not reported yet'];

        foreach (glob(base_path('resources/lang/*/messages.php')) as $languageFile) {
            $messages = include $languageFile;

            foreach ($keys as $key) {
                $this->assertArrayHasKey($key, $messages, $languageFile.' '.$key);
            }
        }
    }

    public function test_the_order_details_delivery_tab_receives_the_courier_tracking_for_the_active_theme(): void
    {
        $customer = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $order = $this->createThirdPartyOrder(customer: $customer);

        $response = $this->actingAs($customer, 'customer')
            ->get(route('account-order-details-delivery-man-info', ['id' => $order->id]))
            ->assertOk();

        $tracking = $response->viewData('deliveryPartnerTracking');
        $this->assertSame('Steadfast', $tracking['delivery_partner']);
        $this->assertSame('TRK-1', $tracking['tracking_number']);
        $response->assertSee('Steadfast')->assertSee('TRK-1')->assertSee($tracking['instruction']);
    }

    private function courierNote(): string
    {
        return translate('Delivered by a courier. Track it on the courier website or app.').' '
            .translate('Contact the delivery partner directly with these tracking details.');
    }

    private function renderPartial(string $partial, ?array $tracking): string
    {
        return view()->file(base_path($partial), ['deliveryPartnerTracking' => $tracking])->render();
    }

    private function createThirdPartyOrder(User $customer): Order
    {
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'order_type' => 'default_type',
            'order_group_id' => 'partner-info-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_PENDING,
            'delivery_type' => OrderService::DELIVERY_TYPE_THIRD_PARTY,
            'delivery_service_name' => 'Steadfast',
            'third_party_delivery_tracking_id' => 'TRK-1',
            'delivery_man_id' => null,
            'created_at' => now(),
        ])->save();

        return $order;
    }

    private function bootStorefrontViewData(): void
    {
        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    private function bootActiveTheme(): void
    {
        $themePath = base_path('resources/themes/'.config('app.theme'));

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);
    }
}

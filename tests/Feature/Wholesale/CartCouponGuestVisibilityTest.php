<?php

namespace Tests\Feature\Wholesale;

use App\Enums\BusinessModule;
use App\Models\Cart;
use App\Models\Category;
use App\Models\User;
use App\Services\New\ColorService;
use App\Utils\RequestMemo;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\View;
use Illuminate\View\View as RenderedView;
use Modules\Wholesale\app\Enums\CheckoutSessionKey;
use Modules\Wholesale\app\Services\CartService;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use Modules\Wholesale\app\Services\Shipping\ShippingTypeService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class CartCouponGuestVisibilityTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresWholesaleAddon;

    private const THEMES = ['default', 'theme_aster'];

    private const COUPON_FORM_MARKER = 'data-wholesale-cart-coupon-form';

    private const COUPON_REGION_MARKER = 'data-wholesale-cart-region="coupon"';

    private const SIDEBAR_VIEW_PATTERN = 'wholesale::themes.*.orders.partials._cart-sidebars';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
    }

    public function test_a_guest_cart_summary_offers_no_coupon_field_in_either_theme(): void
    {
        $guestId = (string) $this->guestId();
        Cart::query()->where(['customer_id' => $guestId, 'is_guest' => CartService::GUEST])->delete();
        $this->addRow(product: $this->createProduct(), customerId: null, guestId: $guestId);

        $sidebarData = $this->captureSidebarData(fn () => $this->withSession([CheckoutSessionKey::GUEST_ID => $guestId])
            ->getJson(route('wholesale.cart.summary'))
            ->assertOk());

        $this->assertFalse($sidebarData['isCustomer']);

        foreach (self::THEMES as $theme) {
            $html = $this->renderSidebar(theme: $theme, data: $sidebarData);

            $this->assertStringNotContainsString(self::COUPON_FORM_MARKER, $html, $theme);
            $this->assertStringNotContainsString(self::COUPON_REGION_MARKER, $html, $theme);
        }
    }

    public function test_a_customer_cart_summary_keeps_the_coupon_field_in_both_themes(): void
    {
        $customer = $this->customer();
        Cart::query()->where(['customer_id' => $customer->id, 'business_module' => BusinessModule::WHOLESALE])->delete();
        $this->addRow(product: $this->createProduct(), customerId: $customer->id, guestId: null);

        $sidebarData = $this->captureSidebarData(fn () => $this->actingAs($customer, 'customer')
            ->getJson(route('wholesale.cart.summary'))
            ->assertOk());

        $this->assertTrue($sidebarData['isCustomer']);

        foreach (self::THEMES as $theme) {
            $this->assertStringContainsString(self::COUPON_FORM_MARKER, $this->renderSidebar(theme: $theme, data: $sidebarData), $theme);
        }
    }

    private function captureSidebarData(callable $request): array
    {
        $sidebarData = [];

        View::composer(self::SIDEBAR_VIEW_PATTERN, function (RenderedView $view) use (&$sidebarData): void {
            $sidebarData = $view->getData();
        });

        $request();

        $this->assertNotSame([], $sidebarData);

        return $sidebarData;
    }

    private function renderSidebar(string $theme, array $data): string
    {
        return view('wholesale::themes.'.$theme.'.orders.partials._cart-sidebars', $data)->render();
    }

    private function addRow(Model $product, ?int $customerId, ?string $guestId): Cart
    {
        $reloaded = $this->reload(productId: $product->id);

        return $this->cartService()->addWholesaleItem(
            product: $reloaded,
            quote: $this->productService()->getPriceQuote($reloaded, [], 60, app(ColorService::class)->getCachedNameMap()),
            customerId: $customerId,
            guestId: $guestId,
            selection: [],
            shippingType: ShippingTypeService::TYPE_CATEGORY_WISE,
            shippingCost: 0.0,
        );
    }

    private function createProduct(): Model
    {
        $product = $this->productService()->create(
            addedBy: ProductWholesaleService::ADDED_BY_ADMIN,
            userId: null,
            shopId: 0,
            data: [
                'lang' => ['en'],
                'name' => ['Wholesale guest coupon fixture'],
                'description' => ['Wholesale guest coupon fixture'],
                'code' => 'WSGCP'.random_int(10000, 99999),
                'category_id' => $this->categoryId(),
                'unit' => 'pc',
                'shipping_cost' => 0,
                'discount' => 0,
                'discount_type' => ProductWholesaleService::DISCOUNT_TYPE_FLAT,
                'tax_model' => ProductWholesaleService::TAX_MODEL_EXCLUDE,
                'minimum_order_qty' => 10,
                'current_stock' => 1000,
                'quantity_based_price' => 1,
                'tier_min_qty' => [10, 50],
                'tier_max_qty' => ['49', ''],
                'tier_unit_price' => [50, 40],
            ],
            colorNames: [],
        );

        $this->productService()->updateStatus($product->id, true);
        $product->newQuery()->whereKey($product->id)->update(['request_status' => ProductWholesaleService::REQUEST_STATUS_APPROVED]);

        return $this->reload(productId: $product->id);
    }

    private function reload(int $productId): Model
    {
        return $this->productService()->findUnscoped($productId, ['wholesaleDetail', 'stocks', 'taxVats.tax', 'category.taxVats.tax']);
    }

    private function customer(): User
    {
        return $this->requireFixture(User::query()->where('id', '>', 0)->where('is_active', 1)->first(), 'active customer');
    }

    private function categoryId(): int
    {
        return (int) $this->requireFixture(
            Category::query()->where('business_module', BusinessModule::WHOLESALE)->where('position', 0)->value('id'),
            'wholesale category',
        );
    }

    private function cartService(): CartService
    {
        return app(CartService::class);
    }

    private function productService(): ProductWholesaleService
    {
        return app(ProductWholesaleService::class);
    }
}

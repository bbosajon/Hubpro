<?php

namespace Tests\Feature\Pos;

use App\Enums\SessionKey;
use App\Models\Admin;
use App\Services\New\Pos\PosCartService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Pos\Support\PosFixtureTrait;
use Tests\TestCase;

class FullyDiscountedCartTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PosFixtureTrait;

    private const FREE_PRODUCT = 1;

    private const WALK_IN_CART = 'walk-in-customer-freecart01';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();

        $this->useEnglishPosSession();
        $this->pinSimpleProduct(productId: self::FREE_PRODUCT, unitPrice: 20);
        DB::table('products')->where('id', self::FREE_PRODUCT)->update([
            'current_stock' => 50,
            'discount' => 100,
            'discount_type' => 'percent',
        ]);

        $this->actingAs(Admin::query()->findOrFail(1), 'admin');
        $this->withSession([
            SessionKey::CURRENT_USER => self::WALK_IN_CART,
            SessionKey::CART_NAME => [self::WALK_IN_CART],
        ]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_cart_of_fully_discounted_lines_prices_to_zero_instead_of_dividing_by_zero(): void
    {
        $this->post(route('admin.retail.pos.add-to-cart'), ['id' => self::FREE_PRODUCT, 'quantity' => 2])->assertOk();
        $this->post(route('admin.retail.pos.update-quantity'), ['key' => self::FREE_PRODUCT, 'quantity' => 3, 'variant' => ''])->assertOk();

        $summary = app(PosCartService::class)->calculateLineSubtotal(
            product: ['unit_price' => 20, 'discount' => 100, 'discount_type' => 'percent'],
            cartItem: ['price' => 20, 'quantity' => 2],
            totalDiscountedPrice: 0,
            cartId: self::WALK_IN_CART,
        );

        $this->assertEquals(0, $summary['productSubtotal']);
        $this->assertEquals(0, $summary['couponDiscount']);
        $this->assertEquals(0, $summary['extraDiscount']);
    }

    public function test_placing_a_fully_discounted_cart_is_refused_as_a_zero_amount_order(): void
    {
        $this->post(route('admin.retail.pos.add-to-cart'), ['id' => self::FREE_PRODUCT, 'quantity' => 1])->assertOk();
        $ordersBefore = DB::table('orders')->count();

        $response = $this->post(route('admin.retail.pos.place-order'), ['type' => 'card', 'amount' => 0.01]);

        $this->assertLessThan(500, $response->getStatusCode());
        $this->assertSame($ordersBefore, DB::table('orders')->count());
    }
}

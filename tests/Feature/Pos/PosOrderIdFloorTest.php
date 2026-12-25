<?php

namespace Tests\Feature\Pos;

use App\Enums\SessionKey;
use App\Models\Admin;
use App\Models\Order;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Pos\Support\PosFixtureTrait;
use Tests\TestCase;

class PosOrderIdFloorTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PosFixtureTrait;

    private const PRODUCT_TWENTY = 1;

    private const FIRST_ORDER_ID = 100001;

    private const WALK_IN_CART = 'walk-in-customer-idfloor01';

    private array $orderTemplate = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();

        $this->useEnglishPosSession();
        $this->pinSimpleProduct(productId: self::PRODUCT_TWENTY, unitPrice: 20);
        DB::table('products')->where('id', self::PRODUCT_TWENTY)->update(['current_stock' => 50]);
        $this->orderTemplate = (array) DB::table('orders')->orderBy('id')->first();
        DB::table('orders')->where('id', '>=', self::FIRST_ORDER_ID)->delete();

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

    public function test_the_first_pos_order_takes_the_floor_id(): void
    {
        $this->placeOrder()->assertOk()->assertJsonMissingPath('status');

        $this->assertSame(self::FIRST_ORDER_ID, (int) session('last_order'));
        $this->assertSame(1, DB::table('order_details')->where('order_id', self::FIRST_ORDER_ID)->where('product_id', self::PRODUCT_TWENTY)->count());
    }

    public function test_a_concurrent_first_order_that_took_the_floor_id_makes_the_pos_order_retry_with_the_next_id(): void
    {
        $template = $this->orderTemplate;
        if ($template === []) {
            $this->markTestSkipped('Test database has no order row to copy for a competing first order.');
        }

        $hasCompetitorInserted = false;
        Order::creating(function () use ($template, &$hasCompetitorInserted): void {
            if ($hasCompetitorInserted) {
                return;
            }
            $hasCompetitorInserted = true;
            DB::table('orders')->insert([...$template, 'id' => self::FIRST_ORDER_ID]);
        });

        $this->placeOrder()->assertOk()->assertJsonMissingPath('status');

        $orderId = (int) session('last_order');
        $this->assertTrue($hasCompetitorInserted);
        $this->assertNotSame(self::FIRST_ORDER_ID, $orderId);
        $this->assertGreaterThan(self::FIRST_ORDER_ID, $orderId);
        $this->assertSame(1, DB::table('order_details')->where('order_id', $orderId)->where('product_id', self::PRODUCT_TWENTY)->count());
        $this->assertSame('POS', DB::table('orders')->where('id', $orderId)->value('order_type'));
    }

    private function placeOrder(): TestResponse
    {
        $view = (string) $this->post(route('admin.retail.pos.add-to-cart'), ['id' => self::PRODUCT_TWENTY, 'quantity' => 1])->assertOk()->json('view');
        preg_match('/name="amount"[^>]*value="([^"]*)"/', $view, $matches);
        $amount = (float) ($matches[1] ?? -1);

        return $this->post(route('admin.retail.pos.place-order'), ['type' => 'cash', 'amount' => $amount, 'paid_amount' => $amount]);
    }
}

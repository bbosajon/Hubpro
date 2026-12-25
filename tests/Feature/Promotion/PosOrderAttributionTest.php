<?php

namespace Tests\Feature\Promotion;

use App\Enums\DealExposureType;
use App\Enums\PromotionType;
use App\Enums\SessionKey;
use App\Models\Admin;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class PosOrderAttributionTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PRODUCT_ID = 1;

    private const QUANTITY = 3;

    private const WALK_IN_CART = 'walk-in-customer-attribution1';

    private const FLASH_DEAL_ID = 990501;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();

        DB::table('products')->where('id', self::PRODUCT_ID)->update(['current_stock' => 50]);
        DB::table('stock_clearance_products')->where('product_id', self::PRODUCT_ID)->delete();
        DB::table('flash_deal_products')->where('product_id', self::PRODUCT_ID)->delete();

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

    public function test_a_discounted_product_in_a_running_flash_deal_is_attributed_to_both_without_changing_the_price(): void
    {
        $this->giveProductDiscount(type: 'percent', amount: 20);
        $this->startFlashDeal();

        $unitPrice = (float) DB::table('products')->where('id', self::PRODUCT_ID)->value('unit_price');

        $line = $this->placeOrderLine();

        $this->assertEqualsWithDelta($unitPrice * 0.2 * self::QUANTITY, (float) $line->discount, 0.0001);
        $this->assertSame(PromotionType::PRODUCT_DISCOUNT, $line->promotion_type);
        $this->assertSame('percent', $line->promotion_discount_type);
        $this->assertSame(DealExposureType::FLASH, $line->deal_type);
        $this->assertSame(self::FLASH_DEAL_ID, (int) $line->deal_id);
        $this->assertSame('Attribution flash', $line->deal_title);
    }

    public function test_a_flash_deal_product_without_a_discount_has_a_deal_tag_and_no_price_promotion(): void
    {
        $this->giveProductDiscount(type: 'percent', amount: 0);
        $this->startFlashDeal();

        $line = $this->placeOrderLine();

        $this->assertEqualsWithDelta(0.0, (float) $line->discount, 0.0001);
        $this->assertNull($line->promotion_type);
        $this->assertSame(DealExposureType::FLASH, $line->deal_type);
    }

    public function test_a_plain_product_has_no_attribution(): void
    {
        $this->giveProductDiscount(type: 'percent', amount: 0);

        $line = $this->placeOrderLine();

        $this->assertNull($line->promotion_type);
        $this->assertNull($line->promotion_id);
        $this->assertNull($line->deal_type);
        $this->assertNull($line->campaign_id);
    }

    private function placeOrderLine(): object
    {
        $payable = $this->payableAmount($this->post(route('admin.retail.pos.add-to-cart'), ['id' => self::PRODUCT_ID, 'quantity' => self::QUANTITY])->assertOk());

        $this->post(route('admin.retail.pos.place-order'), ['type' => 'cash', 'amount' => $payable, 'paid_amount' => $payable])->assertOk()->assertJsonMissingPath('status');

        return DB::table('order_details')->where('order_id', session('last_order'))->sole();
    }

    private function giveProductDiscount(string $type, float $amount): void
    {
        DB::table('products')->where('id', self::PRODUCT_ID)->update(['discount_type' => $type, 'discount' => $amount]);
    }

    private function startFlashDeal(): void
    {
        DB::table('flash_deals')->insert([
            'id' => self::FLASH_DEAL_ID,
            'title' => 'Attribution flash',
            'deal_type' => 'flash_deal',
            'status' => 1,
            'start_date' => Carbon::now()->subDay()->toDateString(),
            'end_date' => Carbon::now()->addDay()->toDateString(),
        ]);
        DB::table('flash_deal_products')->insert(['flash_deal_id' => self::FLASH_DEAL_ID, 'product_id' => self::PRODUCT_ID, 'discount' => 0, 'discount_type' => 'percent']);
    }

    private function payableAmount(TestResponse $response): float
    {
        preg_match('/name="amount"[^>]*value="([^"]*)"/', $response->json('view'), $matches);

        return (float) ($matches[1] ?? -1);
    }
}

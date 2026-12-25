<?php

namespace Tests\Feature\Deliveryman;

use App\Models\DeliverymanWallet;
use App\Models\Seller;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Api\Support\InteractsWithWholesaleDeliveryman;
use Tests\TestCase;

class VendorDeliveryManEarningListTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleDeliveryman;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
    }

    public function test_the_vendor_panel_earning_list_shows_only_delivered_orders(): void
    {
        $seller = $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', 1)->whereHas('shops')->orderBy('id')->first(),
            'approved seller with a shop',
        );
        $deliveryMan = $this->createDeliveryMan(overrides: ['seller_id' => $seller->id]);
        $delivered = $this->createRetailOrder(deliveryMan: $deliveryMan, overrides: ['order_status' => OrderService::STATUS_DELIVERED]);
        $outForDelivery = $this->createRetailOrder(deliveryMan: $deliveryMan, overrides: [
            'order_status' => OrderService::STATUS_OUT_FOR_DELIVERY,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
        ]);

        $response = $this->actingAs($seller, 'seller')
            ->get(route('vendor.delivery-man.wallet.earning', ['id' => $deliveryMan->id]))
            ->assertOk();

        $orderIds = collect($response->viewData('orders')->items())->pluck('id')->all();

        $this->assertSame([$delivered->id], $orderIds);
        $this->assertNotContains($outForDelivery->id, $orderIds);
    }

    public function test_the_overview_and_earning_tabs_show_the_same_withdrawable_balance(): void
    {
        $seller = $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', 1)->whereHas('shops')->orderBy('id')->first(),
            'approved seller with a shop',
        );
        $deliveryMan = $this->createDeliveryMan(overrides: ['seller_id' => $seller->id]);
        DeliverymanWallet::query()->where('delivery_man_id', $deliveryMan->id)->update([
            'current_balance' => 30,
            'cash_in_hand' => 4,
            'pending_withdraw' => 6,
            'total_withdraw' => 10,
        ]);

        $overview = $this->actingAs($seller, 'seller')
            ->get(route('vendor.delivery-man.wallet.index', ['id' => $deliveryMan->id]))
            ->assertOk();
        $earning = $this->actingAs($seller, 'seller')
            ->get(route('vendor.delivery-man.wallet.earning', ['id' => $deliveryMan->id]))
            ->assertOk();

        $this->assertEqualsWithDelta(20.0, (float) $overview->viewData('balances')['withdrawable_balance'], 0.0001);
        $this->assertEqualsWithDelta(20.0, (float) $earning->viewData('withdrawableBalance'), 0.0001);
        $this->assertEqualsWithDelta(40.0, (float) $earning->viewData('totalEarn'), 0.0001);
    }
}

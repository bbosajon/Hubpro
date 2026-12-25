<?php

namespace Tests\Feature\Ledger;

use App\Http\Requests\Admin\Wallet\AddFundRequest;
use App\Services\New\OrderService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class LedgerOpenIssueGuardsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const DELIVERY_MAN_ID = 990077;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_an_admin_wallet_credit_needs_a_reason(): void
    {
        $this->assertTrue($this->addFundErrors(reference: null)->has('reference'));
        $this->assertTrue($this->addFundErrors(reference: '')->has('reference'));
        $this->assertFalse($this->addFundErrors(reference: 'Goodwill for late delivery')->has('reference'));
    }

    public function test_the_referral_reference_cannot_be_typed_by_an_admin(): void
    {
        $this->assertTrue($this->addFundErrors(reference: 'earned_by_referral')->has('reference'));
    }

    public function test_a_delivery_man_with_orders_is_detected(): void
    {
        $orderService = app(OrderService::class);

        $this->assertFalse($orderService->existsForDeliveryMan(deliveryManId: self::DELIVERY_MAN_ID));

        DB::table('orders')->insert([
            'customer_id' => 1, 'is_guest' => 0, 'seller_id' => 1, 'seller_is' => 'seller', 'delivery_man_id' => self::DELIVERY_MAN_ID,
            'order_status' => 'delivered', 'payment_status' => 'paid', 'order_type' => 'default_type', 'order_amount' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertTrue($orderService->existsForDeliveryMan(deliveryManId: self::DELIVERY_MAN_ID));
    }

    public function test_the_api_answers_a_blocked_delete_with_its_own_message(): void
    {
        $this->assertSame(422, config('response.delivery_man_has_orders.http_response_code'));
        $this->assertSame('delivery_man_has_orders_422', config('response.delivery_man_has_orders.identical_code'));
    }

    private function addFundErrors(?string $reference): MessageBag
    {
        $rules = array_intersect_key((new AddFundRequest)->rules(), ['amount' => true, 'reference' => true]);

        return Validator::make(['amount' => 10, 'reference' => $reference], $rules)->errors();
    }
}

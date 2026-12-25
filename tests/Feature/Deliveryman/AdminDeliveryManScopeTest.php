<?php

namespace Tests\Feature\Deliveryman;

use App\Models\Admin;
use App\Models\DeliveryMan;
use App\Models\Seller;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class AdminDeliveryManScopeTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
    }

    public function test_the_admin_cannot_turn_off_a_vendor_delivery_man(): void
    {
        $deliveryMan = $this->createDeliveryMan(sellerId: $this->approvedSeller()->id);

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.people.delivery-man.status-update'), ['id' => $deliveryMan->id])
            ->assertNotFound();

        $this->assertSame(1, (int) DB::table('delivery_men')->where('id', $deliveryMan->id)->value('is_active'));
    }

    public function test_the_admin_turns_off_an_in_house_delivery_man_and_signs_him_out(): void
    {
        $deliveryMan = $this->createDeliveryMan(sellerId: 0);
        $headers = $this->deliveryManHeaders($deliveryMan);

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.people.delivery-man.status-update'), ['id' => $deliveryMan->id])
            ->assertOk();

        $row = DB::table('delivery_men')->where('id', $deliveryMan->id)->first();
        $this->assertSame(0, (int) $row->is_active);
        $this->assertNull($row->auth_token);
        $this->assertNull($row->fcm_token);

        $this->getJson('api/v6/delivery-man/profile', $headers)->assertUnauthorized();
    }

    public function test_the_admin_turns_an_in_house_delivery_man_back_on(): void
    {
        $deliveryMan = $this->createDeliveryMan(sellerId: 0, isActive: 0);

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.people.delivery-man.status-update'), ['id' => $deliveryMan->id, 'status' => 1])
            ->assertOk();

        $this->assertSame(1, (int) DB::table('delivery_men')->where('id', $deliveryMan->id)->value('is_active'));
    }

    public function test_the_admin_cannot_delete_a_vendor_delivery_man(): void
    {
        $deliveryMan = $this->createDeliveryMan(sellerId: $this->approvedSeller()->id);

        $this->actingAs($this->admin(), 'admin')
            ->delete(route('admin.people.delivery-man.delete', ['id' => $deliveryMan->id]))
            ->assertRedirect();

        $this->assertDatabaseHas('delivery_men', ['id' => $deliveryMan->id]);
    }

    public function test_the_admin_deletes_an_in_house_delivery_man(): void
    {
        $deliveryMan = $this->createDeliveryMan(sellerId: 0);

        $this->actingAs($this->admin(), 'admin')
            ->delete(route('admin.people.delivery-man.delete', ['id' => $deliveryMan->id]))
            ->assertRedirect();

        $this->assertDatabaseMissing('delivery_men', ['id' => $deliveryMan->id]);
    }

    public function test_the_admin_edit_form_does_not_open_for_a_vendor_delivery_man(): void
    {
        $deliveryMan = $this->createDeliveryMan(sellerId: $this->approvedSeller()->id);

        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.people.delivery-man.edit', ['id' => $deliveryMan->id]))
            ->assertRedirect(route('admin.people.delivery-man.list'));
    }

    public function test_a_vendor_turning_off_its_delivery_man_signs_him_out_and_cannot_reach_another_vendors(): void
    {
        $seller = $this->approvedSeller();
        $own = $this->createDeliveryMan(sellerId: $seller->id);
        $other = $this->createDeliveryMan(sellerId: 0);
        $headers = $this->deliveryManHeaders($own);

        $this->actingAs($seller, 'seller')
            ->postJson(route('vendor.delivery-man.update-status', ['id' => $own->id]))
            ->assertOk();
        $this->actingAs($seller, 'seller')
            ->postJson(route('vendor.delivery-man.update-status', ['id' => $other->id]))
            ->assertNotFound();

        $this->assertNull(DB::table('delivery_men')->where('id', $own->id)->value('auth_token'));
        $this->assertSame(1, (int) DB::table('delivery_men')->where('id', $other->id)->value('is_active'));
        $this->getJson('api/v6/delivery-man/profile', $headers)->assertUnauthorized();
    }

    public function test_the_vendor_api_turns_off_its_delivery_man_and_answers_not_found_for_another(): void
    {
        $seller = $this->approvedSeller();
        $own = $this->createDeliveryMan(sellerId: $seller->id);
        $other = $this->createDeliveryMan(sellerId: 0);
        $sellerHeaders = $this->sellerHeaders($seller);

        $this->putJson('api/v6/seller/delivery-men/'.$own->id.'/status', ['status' => 0], $sellerHeaders)->assertOk();
        $this->putJson('api/v6/seller/delivery-men/'.$own->id.'/status', ['status' => 0], $sellerHeaders)->assertOk();
        $this->putJson('api/v6/seller/delivery-men/'.$other->id.'/status', ['status' => 0], $sellerHeaders)->assertNotFound();

        $this->assertSame(0, (int) DB::table('delivery_men')->where('id', $own->id)->value('is_active'));
        $this->assertSame(1, (int) DB::table('delivery_men')->where('id', $other->id)->value('is_active'));
    }

    public function test_the_admin_cash_collection_page_does_not_open_for_a_vendor_delivery_man(): void
    {
        $deliveryMan = $this->createDeliveryMan(sellerId: $this->approvedSeller()->id);

        $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.people.delivery-man.collect-cash', ['id' => $deliveryMan->id]))
            ->assertRedirect(route('admin.people.delivery-man.list'))
            ->assertSessionMissing('errors');
    }

    public function test_the_admin_cannot_collect_cash_from_a_vendor_delivery_man(): void
    {
        $deliveryMan = $this->createDeliveryMan(sellerId: $this->approvedSeller()->id);
        $this->createWallet(deliveryManId: $deliveryMan->id, cashInHand: 100);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.delivery-man.cash-receive', ['id' => $deliveryMan->id]), ['amount' => 10])
            ->assertRedirect();

        $this->assertEqualsWithDelta(100, (float) DB::table('deliveryman_wallets')->where('delivery_man_id', $deliveryMan->id)->value('cash_in_hand'), 0.0001);
        $this->assertSame(0, DB::table('delivery_man_transactions')->where('delivery_man_id', $deliveryMan->id)->count());
    }

    public function test_the_admin_collects_cash_from_an_in_house_delivery_man(): void
    {
        $deliveryMan = $this->createDeliveryMan(sellerId: 0);
        $this->createWallet(deliveryManId: $deliveryMan->id, cashInHand: 100);
        $rate = (float) currencyConverter(amount: 1);
        $displayTen = round(10 * ($rate > 0 ? 1 / $rate : 1), 6);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.delivery-man.cash-receive', ['id' => $deliveryMan->id]), ['amount' => $displayTen])
            ->assertRedirect();

        $this->assertEqualsWithDelta(90, (float) DB::table('deliveryman_wallets')->where('delivery_man_id', $deliveryMan->id)->value('cash_in_hand'), 0.01);
    }

    public static function earningPages(): array
    {
        return [
            'earning overview' => ['admin.people.delivery-man.earning-statement-overview'],
            'order wise earning' => ['admin.people.delivery-man.order-wise-earning'],
            'order history' => ['admin.people.delivery-man.order-history-log'],
            'order history export' => ['admin.people.delivery-man.order-history-log-export'],
        ];
    }

    #[DataProvider('earningPages')]
    public function test_the_admin_earning_and_history_pages_do_not_open_for_a_vendor_delivery_man(string $routeName): void
    {
        $deliveryMan = $this->createDeliveryMan(sellerId: $this->approvedSeller()->id);

        $this->actingAs($this->admin(), 'admin')
            ->get(route($routeName, ['id' => $deliveryMan->id]))
            ->assertRedirect(route('admin.people.delivery-man.list'));
    }

    public function test_the_admin_earning_filter_answers_not_found_for_a_vendor_delivery_man(): void
    {
        $deliveryMan = $this->createDeliveryMan(sellerId: $this->approvedSeller()->id);

        $this->actingAs($this->admin(), 'admin')
            ->getJson(route('admin.people.delivery-man.order-wise-earning-list-by-filter', ['id' => $deliveryMan->id]))
            ->assertNotFound()
            ->assertJsonPath('message', translate('Delivery man not found'));
    }

    private function createWallet(int $deliveryManId, float $cashInHand): void
    {
        DB::table('deliveryman_wallets')->insert([
            'delivery_man_id' => $deliveryManId,
            'current_balance' => 0,
            'cash_in_hand' => $cashInHand,
            'pending_withdraw' => 0,
            'total_withdraw' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function createDeliveryMan(int $sellerId, int $isActive = 1): DeliveryMan
    {
        $deliveryMan = new DeliveryMan;
        $deliveryMan->forceFill([
            'seller_id' => $sellerId,
            'f_name' => 'Scope',
            'l_name' => 'Rider',
            'phone' => '01'.random_int(100000000, 999999999),
            'email' => 'admin-scope-rider-'.Str::lower(Str::random(10)).'@example.test',
            'password' => bcrypt(Str::random(16)),
            'is_active' => $isActive,
            'fcm_token' => 'fcm-'.Str::random(20),
        ])->save();

        return $deliveryMan;
    }

    private function approvedSeller(): Seller
    {
        return $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', self::IN_HOUSE_SELLER_ID)->orderBy('id')->first(),
            'approved seller',
        );
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
    }
}

<?php

namespace Tests\Feature\Deliveryman;

use App\Models\Admin;
use App\Models\DeliveryMan;
use App\Models\DeliverymanWallet;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DeliveryManProfileTotalDepositTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PROFILE_URI = 'api/v6/delivery-man/profile';

    private const CASH_IN_HAND = 500.0;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
    }

    public function test_a_delivery_man_with_no_cash_handed_over_has_a_zero_total_deposit(): void
    {
        $deliveryMan = $this->deliveryManWithCash();

        $this->getJson(self::PROFILE_URI, $this->deliveryManHeaders($deliveryMan))
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->assertJsonPath('content.data.total_deposit', 0);
    }

    public function test_total_deposit_is_the_sum_of_the_cash_collected_from_the_delivery_man(): void
    {
        $deliveryMan = $this->deliveryManWithCash();
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');

        foreach ([120, 30] as $usd) {
            $this->actingAs($admin, 'admin')
                ->post(route('admin.people.delivery-man.cash-receive', ['id' => $deliveryMan->id]), ['amount' => $this->displayAmount(usd: $usd)])
                ->assertRedirect();
        }

        $profile = $this->getJson(self::PROFILE_URI, $this->deliveryManHeaders($deliveryMan))->assertOk();

        $this->assertEqualsWithDelta(150, (float) $profile->json('content.data.total_deposit'), 0.01);
        $this->assertEqualsWithDelta(self::CASH_IN_HAND - 150, (float) $profile->json('content.data.cash_in_hand'), 0.01);
    }

    public function test_cash_collected_from_another_delivery_man_is_not_counted(): void
    {
        $deliveryMan = $this->deliveryManWithCash();
        $otherDeliveryMan = $this->deliveryManWithCash();
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');

        $this->actingAs($admin, 'admin')
            ->post(route('admin.people.delivery-man.cash-receive', ['id' => $otherDeliveryMan->id]), ['amount' => $this->displayAmount(usd: 80)])
            ->assertRedirect();

        $this->getJson(self::PROFILE_URI, $this->deliveryManHeaders($deliveryMan))
            ->assertOk()
            ->assertJsonPath('content.data.total_deposit', 0);
    }

    private function displayAmount(float $usd): float
    {
        $rate = (float) currencyConverter(amount: 1);

        return round($usd * ($rate > 0 ? 1 / $rate : 1), 6);
    }

    private function deliveryManWithCash(): DeliveryMan
    {
        $deliveryMan = new DeliveryMan;
        $deliveryMan->forceFill([
            'seller_id' => 0,
            'f_name' => 'Deposit',
            'l_name' => 'Rider',
            'phone' => '01'.random_int(100000000, 999999999),
            'email' => 'deposit-rider-'.Str::lower(Str::random(10)).'@example.test',
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
        ])->save();

        DeliverymanWallet::query()->create(['delivery_man_id' => $deliveryMan->id, 'cash_in_hand' => self::CASH_IN_HAND, 'current_balance' => 0, 'pending_withdraw' => 0, 'total_withdraw' => 0]);

        return $deliveryMan;
    }
}

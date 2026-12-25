<?php

namespace Tests\Feature\Deliveryman;

use App\Models\Admin;
use App\Models\DeliveryMan;
use App\Models\DeliverymanWallet;
use App\Models\Seller;
use App\Services\New\DeliveryManTransactionService;
use App\Services\New\DeliverymanWalletService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DeliveryManCashCollectionHistoryTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const CASH_HISTORY_URI = 'api/v6/delivery-man/cash-collections';

    private const CASH_IN_HAND = 500.0;

    private const FRACTIONAL_CASH_IN_HAND = 13003.0555555;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
    }

    public function test_an_admin_cash_collection_appears_in_the_delivery_mans_cash_history(): void
    {
        $deliveryMan = $this->deliveryManWithCash(sellerId: 0);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.delivery-man.cash-receive', ['id' => $deliveryMan->id]), ['amount' => $this->displayAmount(usd: 120)])
            ->assertRedirect();

        $history = $this->cashHistory(deliveryMan: $deliveryMan);

        $this->assertCount(1, $history);
        $this->assertEqualsWithDelta(120, (float) $this->firstAmount(entry: $history[0]), 0.01);
        $this->assertEqualsWithDelta(self::CASH_IN_HAND - 120, $this->cashInHand(deliveryMan: $deliveryMan), 0.01);
    }

    public function test_a_vendor_cash_collection_appears_in_the_delivery_mans_cash_history_and_the_vendors_collected_cash(): void
    {
        $seller = $this->requireFixture(Seller::query()->where('status', 'approved')->orderBy('id')->first(), 'approved seller');
        $deliveryMan = $this->deliveryManWithCash(sellerId: $seller->id);
        $collectedBefore = (float) DB::table('seller_wallets')->where('seller_id', $seller->id)->value('collected_cash');

        $this->actingAs($seller, 'seller')
            ->post(route('vendor.delivery-man.wallet.cash-collect', ['id' => $deliveryMan->id]), ['amount' => $this->displayAmount(usd: 75)])
            ->assertRedirect();

        $this->assertCount(1, $this->cashHistory(deliveryMan: $deliveryMan));
        $this->assertEqualsWithDelta(self::CASH_IN_HAND - 75, $this->cashInHand(deliveryMan: $deliveryMan), 0.01);
        $this->assertEqualsWithDelta($collectedBefore + 75, (float) DB::table('seller_wallets')->where('seller_id', $seller->id)->value('collected_cash'), 0.01);
    }

    public function test_a_collection_above_cash_in_hand_records_nothing(): void
    {
        $deliveryMan = $this->deliveryManWithCash(sellerId: 0);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.delivery-man.cash-receive', ['id' => $deliveryMan->id]), ['amount' => $this->displayAmount(usd: self::CASH_IN_HAND + 1)])
            ->assertRedirect();

        $this->assertCount(0, $this->cashHistory(deliveryMan: $deliveryMan));
        $this->assertEqualsWithDelta(self::CASH_IN_HAND, $this->cashInHand(deliveryMan: $deliveryMan), 0.01);
    }

    public function test_the_admin_collects_the_shown_cash_in_hand_when_the_stored_value_has_more_decimals(): void
    {
        $deliveryMan = $this->deliveryManWithCash(sellerId: 0, cashInHand: self::FRACTIONAL_CASH_IN_HAND);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.delivery-man.cash-receive', ['id' => $deliveryMan->id]), ['amount' => $this->shownCashInHand(usd: self::FRACTIONAL_CASH_IN_HAND)])
            ->assertRedirect();

        $this->assertCount(1, $this->cashHistory(deliveryMan: $deliveryMan));
        $this->assertEqualsWithDelta(0, $this->cashInHand(deliveryMan: $deliveryMan), 0.0000001);
    }

    public function test_the_admin_cannot_collect_one_cent_above_the_shown_cash_in_hand(): void
    {
        $deliveryMan = $this->deliveryManWithCash(sellerId: 0, cashInHand: self::FRACTIONAL_CASH_IN_HAND);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.delivery-man.cash-receive', ['id' => $deliveryMan->id]), ['amount' => $this->shownCashInHand(usd: self::FRACTIONAL_CASH_IN_HAND) + 0.01])
            ->assertRedirect();

        $this->assertCount(0, $this->cashHistory(deliveryMan: $deliveryMan));
        $this->assertEqualsWithDelta(self::FRACTIONAL_CASH_IN_HAND, $this->cashInHand(deliveryMan: $deliveryMan), 0.0000001);
    }

    public function test_the_vendor_collects_the_shown_cash_in_hand_when_the_stored_value_has_more_decimals(): void
    {
        $seller = $this->requireFixture(Seller::query()->where('status', 'approved')->orderBy('id')->first(), 'approved seller');
        $deliveryMan = $this->deliveryManWithCash(sellerId: $seller->id, cashInHand: self::FRACTIONAL_CASH_IN_HAND);

        $this->actingAs($seller, 'seller')
            ->post(route('vendor.delivery-man.wallet.cash-collect', ['id' => $deliveryMan->id]), ['amount' => $this->shownCashInHand(usd: self::FRACTIONAL_CASH_IN_HAND)])
            ->assertRedirect();

        $this->assertCount(1, $this->cashHistory(deliveryMan: $deliveryMan));
        $this->assertEqualsWithDelta(0, $this->cashInHand(deliveryMan: $deliveryMan), 0.0000001);
    }

    public function test_a_part_of_the_shown_cash_leaves_the_rest_in_hand(): void
    {
        $service = $this->app->make(DeliverymanWalletService::class);
        $usdPerDisplayUnit = (float) currencyConverter(amount: 1);
        $collected = $service->collectableCash(cashInHand: self::FRACTIONAL_CASH_IN_HAND, requestedAmount: $this->displayAmount(usd: 100), usdPerDisplayUnit: $usdPerDisplayUnit);

        $this->assertEqualsWithDelta(100, $collected, 0.01);
        $this->assertNull($service->collectableCash(cashInHand: self::FRACTIONAL_CASH_IN_HAND, requestedAmount: 0, usdPerDisplayUnit: $usdPerDisplayUnit));
    }

    public function test_a_failed_cash_in_hand_deduction_records_no_collection(): void
    {
        $deliveryMan = $this->deliveryManWithCash(sellerId: 0);
        $this->app->bind(DeliverymanWalletService::class, fn ($app) => new class($app->make(DeliverymanWallet::class)) extends DeliverymanWalletService
        {
            public function deductCashInHand(int $deliverymanId, float $amount): bool
            {
                return false;
            }
        });

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.delivery-man.cash-receive', ['id' => $deliveryMan->id]), ['amount' => $this->displayAmount(usd: 50)])
            ->assertRedirect();

        $this->assertCount(0, $this->cashHistory(deliveryMan: $deliveryMan));
    }

    public function test_the_service_only_records_cash_collections_and_never_pretends_to_save_rows(): void
    {
        $this->assertFalse(method_exists(DeliveryManTransactionService::class, 'create'));
        $this->assertTrue(method_exists(DeliveryManTransactionService::class, 'recordCashCollection'));
    }

    private function cashHistory(DeliveryMan $deliveryMan): array
    {
        return $this->getJson(self::CASH_HISTORY_URI, $this->deliveryManHeaders($deliveryMan))
            ->assertOk()
            ->json('content.data') ?? [];
    }

    private function firstAmount(array $entry): mixed
    {
        return $entry['amount'] ?? $entry['credit'] ?? $entry['collected_amount'] ?? null;
    }

    private function cashInHand(DeliveryMan $deliveryMan): float
    {
        return (float) DeliverymanWallet::query()->where('delivery_man_id', $deliveryMan->id)->value('cash_in_hand');
    }

    private function displayAmount(float $usd): float
    {
        return round($usd * $this->exchangeRate(), 6);
    }

    private function exchangeRate(): float
    {
        $rate = (float) currencyConverter(amount: 1);

        return $rate > 0 ? 1 / $rate : 1;
    }

    private function shownCashInHand(float $usd): float
    {
        return roundCurrencyHalfUp(amount: $usd * $this->exchangeRate());
    }

    private function deliveryManWithCash(int $sellerId, float $cashInHand = self::CASH_IN_HAND): DeliveryMan
    {
        $deliveryMan = new DeliveryMan;
        $deliveryMan->forceFill([
            'seller_id' => $sellerId,
            'f_name' => 'Cash',
            'l_name' => 'Rider',
            'phone' => '01'.random_int(100000000, 999999999),
            'email' => 'cash-rider-'.Str::lower(Str::random(10)).'@example.test',
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
            'auth_token' => Str::random(50),
        ])->save();

        DeliverymanWallet::query()->create(['delivery_man_id' => $deliveryMan->id, 'cash_in_hand' => $cashInHand, 'current_balance' => 0, 'pending_withdraw' => 0, 'total_withdraw' => 0]);

        return $deliveryMan;
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
    }
}

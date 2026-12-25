<?php

namespace Tests\Feature\Vendor;

use App\Models\Seller;
use App\Services\New\WithdrawRequestService;
use App\Utils\RequestMemo;
use Devrabiul\ToastMagic\ToastMagic;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class WithdrawMethodAvailabilityTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    private const API_WITHDRAWS = 'api/v6/seller/withdraws';

    private const WALLET_TOTAL_EARNING = 500;

    private const WITHDRAW_AMOUNT = 40;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        DB::table('business_settings')->updateOrInsert(['type' => 'currency_model'], ['value' => 'single_currency']);
        Cache::flush();
        RequestMemo::flush();
    }

    public static function unavailableMethods(): array
    {
        return [
            'inactive vendor method' => [['is_active' => 0, 'vendor_status' => 1, 'customer_status' => 0]],
            'customer-only method' => [['is_active' => 1, 'vendor_status' => 0, 'customer_status' => 1]],
        ];
    }

    #[DataProvider('unavailableMethods')]
    public function test_the_vendor_panel_refuses_a_withdraw_against_an_unavailable_method(array $flags): void
    {
        $seller = $this->sellerWithEarnings();
        $methodId = $this->createMethod(flags: $flags);

        $this->actingAs($seller, 'seller')
            ->post(route('vendor.business-settings.withdraw.add'), ['withdraw_method' => $methodId, 'amount' => self::WITHDRAW_AMOUNT])
            ->assertRedirect()
            ->assertSessionHasErrors('withdraw_method');

        $this->assertDatabaseMissing('withdraw_requests', ['seller_id' => $seller->id, 'withdrawal_method_id' => $methodId]);
        $this->assertWalletUntouched(seller: $seller);
    }

    #[DataProvider('unavailableMethods')]
    public function test_the_vendor_api_refuses_a_withdraw_against_an_unavailable_method(array $flags): void
    {
        $seller = $this->sellerWithEarnings();
        $methodId = $this->createMethod(flags: $flags);

        $this->postJson(self::API_WITHDRAWS, ['withdraw_method' => $methodId, 'amount' => self::WITHDRAW_AMOUNT], $this->sellerApiHeaders(seller: $seller))
            ->assertStatus(422)
            ->assertJsonPath('errors.0.error_code', 'withdraw_method');

        $this->assertDatabaseMissing('withdraw_requests', ['seller_id' => $seller->id, 'withdrawal_method_id' => $methodId]);
        $this->assertWalletUntouched(seller: $seller);
    }

    #[DataProvider('unavailableMethods')]
    public function test_a_pending_withdraw_cannot_be_moved_onto_an_unavailable_method(array $flags): void
    {
        $seller = $this->sellerWithEarnings();
        $payableMethodId = $this->createMethod(flags: ['is_active' => 1, 'vendor_status' => 1, 'customer_status' => 0]);
        $unavailableMethodId = $this->createMethod(flags: $flags);
        $withdrawRequestId = (int) DB::table('withdraw_requests')->insertGetId([
            'seller_id' => $seller->id,
            'amount' => self::WITHDRAW_AMOUNT,
            'withdrawal_method_id' => $payableMethodId,
            'approved' => WithdrawRequestService::APPROVAL_PENDING,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($seller, 'seller')
            ->post(route('vendor.business-settings.withdraw.update'), [
                'withdraw_request_id' => $withdrawRequestId,
                'withdraw_method' => $unavailableMethodId,
                'amount' => self::WITHDRAW_AMOUNT,
            ])
            ->assertSessionHasErrors('withdraw_method');

        $this->putJson(self::API_WITHDRAWS.'/'.$withdrawRequestId, ['withdraw_method' => $unavailableMethodId, 'amount' => self::WITHDRAW_AMOUNT], $this->sellerApiHeaders(seller: $seller))
            ->assertStatus(422)
            ->assertJsonPath('errors.0.error_code', 'withdraw_method');

        $this->assertDatabaseHas('withdraw_requests', ['id' => $withdrawRequestId, 'withdrawal_method_id' => $payableMethodId]);
    }

    #[DataProvider('unavailableMethods')]
    public function test_a_payout_account_cannot_be_saved_against_an_unavailable_method(array $flags): void
    {
        $seller = $this->sellerWithEarnings();
        $methodId = $this->createMethod(flags: $flags);
        $methodName = 'Unavailable account '.Str::random(6);

        $this->actingAs($seller, 'seller')
            ->postJson(route('vendor.shop.payment-information.add'), ['method_name' => $methodName, 'withdraw_method_id' => $methodId])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.error_code', 'withdraw_method_id');

        $this->postJson('api/v6/seller/payment-methods', ['method_name' => $methodName, 'withdraw_method_id' => $methodId], $this->sellerApiHeaders(seller: $seller))
            ->assertStatus(422)
            ->assertJsonPath('errors.0.error_code', 'withdraw_method_id');

        $this->assertDatabaseMissing('vendor_withdraw_method_infos', ['user_id' => $seller->id, 'withdraw_method_id' => $methodId]);
    }

    public function test_a_payout_account_is_saved_against_an_active_vendor_method(): void
    {
        $seller = $this->sellerWithEarnings();
        $methodId = $this->createMethod(flags: ['is_active' => 1, 'vendor_status' => 1, 'customer_status' => 0]);

        $this->postJson('api/v6/seller/payment-methods', ['method_name' => 'Payable account '.Str::random(6), 'withdraw_method_id' => $methodId], $this->sellerApiHeaders(seller: $seller))
            ->assertSuccessful();

        $this->assertDatabaseHas('vendor_withdraw_method_infos', ['user_id' => $seller->id, 'withdraw_method_id' => $methodId]);
    }

    public function test_an_active_vendor_method_still_accepts_a_withdraw_on_both_surfaces(): void
    {
        $seller = $this->sellerWithEarnings();
        $methodId = $this->createMethod(flags: ['is_active' => 1, 'vendor_status' => 1, 'customer_status' => 0]);

        $this->actingAs($seller, 'seller')
            ->post(route('vendor.business-settings.withdraw.add'), ['withdraw_method' => $methodId, 'amount' => self::WITHDRAW_AMOUNT])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->postJson(self::API_WITHDRAWS, ['withdraw_method' => $methodId, 'amount' => self::WITHDRAW_AMOUNT], $this->sellerApiHeaders(seller: $seller))
            ->assertCreated();

        $this->assertSame(2, DB::table('withdraw_requests')->where('seller_id', $seller->id)->where('withdrawal_method_id', $methodId)->count());
    }

    public function test_the_vendor_panel_says_a_withdraw_above_the_withdrawable_balance_is_too_much(): void
    {
        $seller = $this->sellerWithEarnings();
        $methodId = $this->createMethod(flags: ['is_active' => 1, 'vendor_status' => 1, 'customer_status' => 0]);

        $this->actingAs($seller, 'seller')
            ->withSession(['local' => 'en'])
            ->post(route('vendor.business-settings.withdraw.add'), ['withdraw_method' => $methodId, 'amount' => self::WALLET_TOTAL_EARNING + 1])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $messages = collect(session(ToastMagic::SESSION_KEY, []))->pluck('message')->all();
        $this->assertContains('Withdraw request amount can not be more than withdrawable balance', $messages);
        $this->assertDatabaseMissing('withdraw_requests', ['seller_id' => $seller->id, 'withdrawal_method_id' => $methodId]);
        $this->assertWalletUntouched(seller: $seller);
    }

    public function test_a_vendor_with_commission_due_cannot_withdraw_on_either_surface(): void
    {
        $seller = $this->sellerWithEarnings();
        DB::table('seller_wallets')->where('seller_id', $seller->id)->update(['commission_due' => 25]);
        $methodId = $this->createMethod(flags: ['is_active' => 1, 'vendor_status' => 1, 'customer_status' => 0]);

        $this->actingAs($seller, 'seller')
            ->withSession(['local' => 'en'])
            ->post(route('vendor.business-settings.withdraw.add'), ['withdraw_method' => $methodId, 'amount' => self::WITHDRAW_AMOUNT])
            ->assertRedirect()
            ->assertSessionHasErrors(['amount' => 'Pay the commission due before you withdraw']);

        $this->postJson(self::API_WITHDRAWS, ['withdraw_method' => $methodId, 'amount' => self::WITHDRAW_AMOUNT], $this->sellerApiHeaders(seller: $seller))
            ->assertStatus(422)
            ->assertJsonPath('errors.0.error_code', 'amount');

        $this->assertDatabaseMissing('withdraw_requests', ['seller_id' => $seller->id, 'withdrawal_method_id' => $methodId]);
        $this->assertWalletUntouched(seller: $seller);
    }

    private function assertWalletUntouched(Seller $seller): void
    {
        $wallet = DB::table('seller_wallets')->where('seller_id', $seller->id)->first();

        $this->assertEqualsWithDelta(self::WALLET_TOTAL_EARNING, (float) $wallet->total_earning, 0.0001);
        $this->assertEqualsWithDelta(0.0, (float) $wallet->pending_withdraw, 0.0001);
    }

    private function createMethod(array $flags): int
    {
        return (int) DB::table('withdrawal_methods')->insertGetId([
            'method_name' => 'Availability '.Str::random(8),
            'method_fields' => json_encode([]),
            'is_default' => 0,
            ...$flags,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function sellerWithEarnings(): Seller
    {
        $seller = $this->requireFixture(
            Seller::query()
                ->where('status', 'approved')
                ->where('id', '!=', self::IN_HOUSE_SELLER_ID)
                ->whereHas('shops', fn ($shops) => $shops->where('author_type', 'vendor'))
                ->orderBy('id')
                ->first(),
            'approved seller with a vendor shop',
        );

        DB::table('seller_wallets')->updateOrInsert(['seller_id' => $seller->id], [
            'total_earning' => self::WALLET_TOTAL_EARNING,
            'withdrawn' => 0,
            'commission_given' => 0,
            'commission_due' => 0,
            'pending_withdraw' => 0,
            'delivery_charge_earned' => 0,
            'collected_cash' => 0,
            'total_tax_collected' => 0,
            'updated_at' => now(),
        ]);

        return $seller;
    }

    private function sellerApiHeaders(Seller $seller): array
    {
        $token = Str::random(40);
        DB::table('sellers')->where('id', $seller->id)->update(['auth_token' => hash('sha256', $token)]);

        return ['Authorization' => 'Bearer '.$token];
    }
}

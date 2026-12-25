<?php

namespace Tests\Feature\Wallet;

use App\Contracts\AuctionAccountSummaryProvider;
use App\Contracts\AuctionCommissionDueSettler;
use App\Enums\LedgerAccount;
use App\Events\VendorCommissionDueBalancePaymentRequestedEvent;
use App\Events\VendorCommissionDueOfflinePaymentRequestedEvent;
use App\Events\VendorCommissionDuePaymentReceivedEvent;
use App\Models\Admin;
use App\Models\Seller;
use App\Services\BusinessModule\NullAuctionAccountSummaryProvider;
use App\Services\BusinessModule\NullAuctionCommissionDueSettler;
use App\Services\New\VendorCommissionDuePaymentService;
use App\Services\New\VendorWalletService;
use App\Utils\RequestMemo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class VendorCommissionDuePaymentTest extends ContractTestCase
{
    use AppliesHttpViewSettings;
    use PinsBusinessSettings;
    use SeedsMobileAuth;

    protected string $apiPrefix = 'api/v6';

    private static int $tokenBatch = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(AuctionCommissionDueSettler::class, new NullAuctionCommissionDueSettler);
        $this->pinBusinessSetting(type: 'offline_payment', value: ['status' => 1]);
    }

    #[Test]
    public function paying_from_the_balance_clears_the_whole_due_and_lowers_the_balance_and_held_cash(): void
    {
        $sellerId = $this->wallet(totalEarning: 2000, commissionDue: 1441.6, collectedCash: 1500);

        $payment = $this->payFromBalance(sellerId: $sellerId);

        $this->assertSame(VendorCommissionDuePaymentService::OUTCOME_OK, $payment->outcome);
        $this->assertEqualsWithDelta(1441.6, $payment->amountPaid, 0.0001);
        $this->assertWallet(sellerId: $sellerId, totalEarning: 558.4, commissionDue: 0, commissionGiven: 1441.6, collectedCash: 58.4);
        $row = DB::table('vendor_commission_due_payments')->where('seller_id', $sellerId)->sole();
        $this->assertSame(VendorCommissionDuePaymentService::METHOD_WALLET, $row->payment_method);
        $this->assertSame(VendorCommissionDuePaymentService::STATUS_PAID, $row->payment_status);
        $this->assertSame([
            [LedgerAccount::PAYABLE_TO_VENDORS, 1441.6, 0.0, LedgerAccount::PARTY_SELLER, (string) $sellerId],
            [LedgerAccount::CASH_HELD_BY_VENDORS, 0.0, 1441.6, LedgerAccount::PARTY_SELLER, (string) $sellerId],
        ], $this->journalLines(key: 'vendor_commission_due:'.$row->id));
    }

    #[Test]
    public function a_balance_below_the_total_due_or_negative_cannot_pay_and_changes_nothing(): void
    {
        foreach ([1000.0, -29.7] as $balance) {
            $sellerId = $this->wallet(totalEarning: $balance, commissionDue: 1441.6, collectedCash: 1500);

            $this->assertSame(VendorCommissionDuePaymentService::REASON_INSUFFICIENT_BALANCE, $this->payFromBalance(sellerId: $sellerId)->outcome);
            $this->assertWallet(sellerId: $sellerId, totalEarning: $balance, commissionDue: 1441.6, commissionGiven: 0, collectedCash: 1500);
            $this->assertSame(0, DB::table('vendor_commission_due_payments')->where('seller_id', $sellerId)->count());
        }
    }

    #[Test]
    public function held_cash_never_goes_below_zero_when_the_due_is_paid(): void
    {
        $sellerId = $this->wallet(totalEarning: 100, commissionDue: 40, collectedCash: 10);

        $this->assertSame(VendorCommissionDuePaymentService::OUTCOME_OK, $this->payFromBalance(sellerId: $sellerId)->outcome);

        $this->assertWallet(sellerId: $sellerId, totalEarning: 60, commissionDue: 0, commissionGiven: 40, collectedCash: 0);
    }

    #[Test]
    public function nothing_due_is_refused(): void
    {
        $sellerId = $this->wallet(totalEarning: 100, commissionDue: 0, collectedCash: 0);

        $this->assertSame(VendorCommissionDuePaymentService::REASON_NOTHING_DUE, $this->payFromBalance(sellerId: $sellerId)->outcome);
    }

    #[Test]
    public function a_gateway_payment_settles_the_due_once_per_payment_request_and_posts_a_gateway_journal(): void
    {
        $sellerId = $this->wallet(totalEarning: 0, commissionDue: 50, collectedCash: 80);

        vendor_commission_due_success($this->gatewayPaymentData(sellerId: $sellerId, orderAmount: 50, requestId: 'vcd-1'));
        vendor_commission_due_success($this->gatewayPaymentData(sellerId: $sellerId, orderAmount: 50, requestId: 'vcd-1'));

        $this->assertWallet(sellerId: $sellerId, totalEarning: 0, commissionDue: 0, commissionGiven: 50, collectedCash: 30);
        $row = DB::table('vendor_commission_due_payments')->where('seller_id', $sellerId)->sole();
        $this->assertSame('payment_request:vcd-1', $row->reference);
        $this->assertSame([
            [LedgerAccount::PAYMENT_GATEWAY_CLEARING, 50.0, 0.0, null, null],
            [LedgerAccount::CASH_HELD_BY_VENDORS, 0.0, 50.0, LedgerAccount::PARTY_SELLER, (string) $sellerId],
        ], $this->journalLines(key: 'vendor_commission_due:'.$row->id));
    }

    #[Test]
    public function a_gateway_payment_above_the_current_due_adds_the_rest_to_the_withdrawable_balance(): void
    {
        $sellerId = $this->wallet(totalEarning: 0, commissionDue: 30, collectedCash: 80);

        vendor_commission_due_success($this->gatewayPaymentData(sellerId: $sellerId, orderAmount: 50, requestId: 'vcd-2'));

        $this->assertWallet(sellerId: $sellerId, totalEarning: 20, commissionDue: 0, commissionGiven: 30, collectedCash: 50);
        $row = DB::table('vendor_commission_due_payments')->where('seller_id', $sellerId)->sole();
        $this->assertEqualsWithDelta(20.0, (float) $row->credited_amount, 0.0001);
    }

    #[Test]
    public function an_offline_payment_waits_for_admin_and_blocks_a_second_payment(): void
    {
        $sellerId = $this->wallet(totalEarning: 5000, commissionDue: 75, collectedCash: 100);

        $submission = $this->submitOffline(sellerId: $sellerId, methodId: $this->offlineMethod());

        $this->assertSame(VendorCommissionDuePaymentService::OUTCOME_OK, $submission->outcome);
        $this->assertSame(75.0, $submission->amount);
        $row = DB::table('vendor_commission_due_payments')->where('seller_id', $sellerId)->sole();
        $this->assertSame(VendorCommissionDuePaymentService::STATUS_PENDING, $row->payment_status);
        $this->assertSame('ACC-9', json_decode($row->payment_info, true)['account_number']);
        $this->assertWallet(sellerId: $sellerId, totalEarning: 5000, commissionDue: 75, commissionGiven: 0, collectedCash: 100);

        $this->assertSame(VendorCommissionDuePaymentService::REASON_PAYMENT_IN_REVIEW, $this->submitOffline(sellerId: $sellerId, methodId: $this->offlineMethod())->outcome);
        $this->assertSame(VendorCommissionDuePaymentService::REASON_PAYMENT_IN_REVIEW, $this->payFromBalance(sellerId: $sellerId)->outcome);
    }

    #[Test]
    public function an_offline_payment_missing_a_required_field_is_refused(): void
    {
        $sellerId = $this->wallet(totalEarning: 0, commissionDue: 75, collectedCash: 100);

        $submission = new VendorCommissionDueOfflinePaymentRequestedEvent(sellerId: $sellerId, offlineMethodId: $this->offlineMethod(), input: ['payment_note' => 'x']);
        event($submission);

        $this->assertSame(VendorCommissionDuePaymentService::REASON_OFFLINE_FIELDS_MISSING, $submission->outcome);
    }

    #[Test]
    public function approving_an_offline_payment_settles_it_once_with_a_bank_journal(): void
    {
        $sellerId = $this->wallet(totalEarning: 0, commissionDue: 75, collectedCash: 100);
        $this->submitOffline(sellerId: $sellerId, methodId: $this->offlineMethod());
        $paymentId = (int) DB::table('vendor_commission_due_payments')->where('seller_id', $sellerId)->value('id');

        $this->assertSame(VendorCommissionDuePaymentService::OUTCOME_OK, $this->approve(sellerId: $sellerId, paymentId: $paymentId, orderAmount: 75)->outcome);
        $this->assertSame(VendorCommissionDuePaymentService::REASON_NOT_PENDING, $this->approve(sellerId: $sellerId, paymentId: $paymentId, orderAmount: 75)->outcome);

        $this->assertWallet(sellerId: $sellerId, totalEarning: 0, commissionDue: 0, commissionGiven: 75, collectedCash: 25);
        $this->assertSame(VendorCommissionDuePaymentService::STATUS_PAID, DB::table('vendor_commission_due_payments')->where('id', $paymentId)->value('payment_status'));
        $this->assertSame([
            [LedgerAccount::BANK, 75.0, 0.0, null, null],
            [LedgerAccount::CASH_HELD_BY_VENDORS, 0.0, 75.0, LedgerAccount::PARTY_SELLER, (string) $sellerId],
        ], $this->journalLines(key: 'vendor_commission_due:'.$paymentId));
    }

    #[Test]
    public function approval_is_refused_when_the_due_dropped_after_the_offline_payment_was_sent(): void
    {
        $sellerId = $this->wallet(totalEarning: 0, commissionDue: 75, collectedCash: 100);
        $this->submitOffline(sellerId: $sellerId, methodId: $this->offlineMethod());
        $paymentId = (int) DB::table('vendor_commission_due_payments')->where('seller_id', $sellerId)->value('id');
        app(VendorWalletService::class)->settleCommissionDueFromCollectedCash(sellerId: $sellerId, collectedAmount: 30);

        $this->assertSame(VendorCommissionDuePaymentService::REASON_DUE_CHANGED, $this->approve(sellerId: $sellerId, paymentId: $paymentId, orderAmount: 75)->outcome);

        $this->assertSame(VendorCommissionDuePaymentService::STATUS_PENDING, DB::table('vendor_commission_due_payments')->where('id', $paymentId)->value('payment_status'));
        $this->assertWallet(sellerId: $sellerId, totalEarning: 0, commissionDue: 45, commissionGiven: 30, collectedCash: 100);
    }

    #[Test]
    public function rejecting_an_offline_payment_changes_no_money_and_frees_the_vendor_to_pay_again(): void
    {
        $sellerId = $this->wallet(totalEarning: 100, commissionDue: 75, collectedCash: 100);
        $this->submitOffline(sellerId: $sellerId, methodId: $this->offlineMethod());
        $paymentId = (int) DB::table('vendor_commission_due_payments')->where('seller_id', $sellerId)->value('id');

        $this->assertTrue(app(VendorCommissionDuePaymentService::class)->rejectPendingOffline(id: $paymentId, reviewedBy: 1, note: 'Wrong reference'));

        $row = DB::table('vendor_commission_due_payments')->where('id', $paymentId)->first();
        $this->assertSame(VendorCommissionDuePaymentService::STATUS_REJECTED, $row->payment_status);
        $this->assertSame('Wrong reference', json_decode($row->payment_info, true)['rejection_note']);
        $this->assertWallet(sellerId: $sellerId, totalEarning: 100, commissionDue: 75, commissionGiven: 0, collectedCash: 100);
        $this->assertSame(VendorCommissionDuePaymentService::OUTCOME_OK, $this->payFromBalance(sellerId: $sellerId)->outcome);
    }

    #[Test]
    public function the_seller_wallet_endpoint_returns_the_single_total_and_keeps_withdraw_open_for_order_due(): void
    {
        $seller = $this->seller();
        $this->wallet(totalEarning: 2000, commissionDue: 1441.6, collectedCash: 1500, sellerId: $seller['id']);

        $response = $this->getJson($this->url('seller/wallet'), $this->bearer($seller['token']));

        $response->assertOk();
        $this->assertSame('pay_due', $response->json('content.data.withdraw_action'));
        $this->assertEqualsWithDelta(1441.6, $response->json('content.data.commission_due'), 0.0001);
        $this->assertEqualsWithDelta(1441.6, $response->json('content.data.commission_due_payment.total_due'), 0.0001);
        $this->assertTrue($response->json('content.data.commission_due_payment.can_pay'));
        $this->assertTrue($response->json('content.data.commission_due_payment.can_pay_from_balance'));
        $this->assertFalse($response->json('content.data.commission_due_payment.is_in_review'));
        $this->assertArrayHasKey('gateways', $response->json('content.data.commission_due_payment.payment_options'));
    }

    #[Test]
    public function the_seller_wallet_endpoint_refuses_balance_payment_for_a_negative_balance(): void
    {
        $seller = $this->seller();
        $this->wallet(totalEarning: -29.7, commissionDue: 1441.6, collectedCash: 1500, sellerId: $seller['id']);

        $response = $this->getJson($this->url('seller/wallet'), $this->bearer($seller['token']));

        $this->assertFalse($response->json('content.data.commission_due_payment.can_pay_from_balance'));
        $this->assertSame('pay_due', $response->json('content.data.withdraw_action'));

        $pay = $this->postJson($this->url('seller/wallet/pay-commission-due'), ['payment_method' => VendorCommissionDuePaymentService::METHOD_WALLET], $this->bearer($seller['token']));

        $pay->assertStatus(422);
        $this->assertSame('commission_due_insufficient_balance_422', $pay->json('identical_code'));
    }

    #[Test]
    public function the_pay_endpoint_pays_from_the_balance(): void
    {
        $seller = $this->seller();
        $this->wallet(totalEarning: 100, commissionDue: 40, collectedCash: 40, sellerId: $seller['id']);

        $response = $this->postJson($this->url('seller/wallet/pay-commission-due'), ['payment_method' => VendorCommissionDuePaymentService::METHOD_WALLET], $this->bearer($seller['token']));

        $response->assertOk();
        $this->assertSame('commission_due_paid_from_balance_200', $response->json('identical_code'));
        $this->assertEqualsWithDelta(40.0, $response->json('content.data.amount_paid'), 0.0001);
    }

    #[Test]
    public function the_pay_endpoint_validates_the_payment_method_and_needs_a_seller_token(): void
    {
        $seller = $this->seller();

        $this->postJson($this->url('seller/wallet/pay-commission-due'), ['payment_method' => 'not-a-method'], $this->bearer($seller['token']))->assertStatus(422);
        $this->postJson($this->url('seller/wallet/pay-commission-due'), ['payment_method' => VendorCommissionDuePaymentService::METHOD_WALLET])->assertUnauthorized();
    }

    #[Test]
    public function the_withdraw_page_shows_one_total_commission_due_card_with_the_pay_button(): void
    {
        $sellerId = $this->wallet(totalEarning: -29.7, commissionDue: 1441.6, collectedCash: 1500);

        $response = $this->withSession(['local' => 'en'])->actingAs(Seller::query()->findOrFail($sellerId), 'seller')
            ->get(route('vendor.business-settings.withdraw.index'));

        $response->assertOk();
        $response->assertSee('Total Commission Due');
        $response->assertSee('Pay Commission Due');
        $response->assertSee('pay-commission-due-modal', false);
        $response->assertDontSee('commission-due-pay-balance', false);
        $response->assertDontSee('auction-wallet-pay-due-modal', false);
        $response->assertSeeInOrder(['Total Commission Due', 'Pay Commission Due', 'Pending Withdraw', 'Withdrawable balance']);
        $response->assertDontSee('Due to no balance this button is disabled');
    }

    #[Test]
    public function the_withdraw_page_keeps_the_withdrawable_balance_in_the_large_card_when_nothing_is_due(): void
    {
        $sellerId = $this->wallet(totalEarning: 250, commissionDue: 0, collectedCash: 0);

        $response = $this->withSession(['local' => 'en'])->actingAs(Seller::query()->findOrFail($sellerId), 'seller')
            ->get(route('vendor.business-settings.withdraw.index'));

        $response->assertOk();
        $response->assertSeeInOrder(['Withdrawable balance', 'Ready to request as a withdrawal', 'Pending Withdraw', 'Total Commission Due']);
        $response->assertDontSee('Pay Commission Due');
        $response->assertDontSee('pay-commission-due-modal', false);
    }

    #[Test]
    public function the_panel_pays_the_due_from_the_balance(): void
    {
        $sellerId = $this->wallet(totalEarning: 100, commissionDue: 40, collectedCash: 40);

        $this->withSession(['local' => 'en'])->actingAs(Seller::query()->findOrFail($sellerId), 'seller')
            ->from(route('vendor.business-settings.withdraw.index'))
            ->post(route('vendor.business-settings.withdraw.pay-commission-due'), ['payment_method' => VendorCommissionDuePaymentService::METHOD_WALLET])
            ->assertRedirect(route('vendor.business-settings.withdraw.index'));

        $this->assertWallet(sellerId: $sellerId, totalEarning: 60, commissionDue: 0, commissionGiven: 40, collectedCash: 0);
    }

    #[Test]
    public function returning_from_a_gateway_shows_the_result_and_cleans_the_url(): void
    {
        $seller = Seller::query()->findOrFail($this->wallet(totalEarning: 0, commissionDue: 40, collectedCash: 40));

        $this->withSession(['local' => 'en'])->actingAs($seller, 'seller')
            ->get(route('vendor.business-settings.withdraw.index', ['flag' => 'success']))
            ->assertRedirect(route('vendor.business-settings.withdraw.index'));
        $this->withSession(['local' => 'en'])->actingAs($seller, 'seller')
            ->get(route('vendor.business-settings.withdraw.index', ['flag' => 'fail']))
            ->assertRedirect(route('vendor.business-settings.withdraw.index'));
    }

    #[Test]
    public function the_panel_gateway_choice_creates_a_payment_request_for_the_total_due(): void
    {
        $gateway = collect(\App\Utils\getPaymentGateways())->pluck('key_name')->first();

        if ($gateway === null) {
            $this->markTestSkipped('No active payment gateway in this database.');
        }

        $sellerId = $this->wallet(totalEarning: 0, commissionDue: 40, collectedCash: 40);

        $response = $this->withSession(['local' => 'en'])->actingAs(Seller::query()->findOrFail($sellerId), 'seller')
            ->from(route('vendor.business-settings.withdraw.index'))
            ->post(route('vendor.business-settings.withdraw.pay-commission-due'), ['payment_method' => $gateway]);

        $response->assertRedirectContains('payment_id=');
        $paymentRequest = DB::table('payment_requests')->where(['payer_id' => $sellerId, 'attribute' => VendorCommissionDuePaymentService::PAYMENT_ATTRIBUTE])->sole();
        $this->assertSame(VendorCommissionDuePaymentService::SUCCESS_HOOK, $paymentRequest->success_hook);
        $this->assertSame(40.0, (float) json_decode($paymentRequest->additional_data, true)['order_amount']);
    }

    #[Test]
    public function coming_back_from_a_gateway_that_never_opened_shows_why_the_payment_did_not_happen(): void
    {
        $gateway = collect(\App\Utils\getPaymentGateways())->pluck('key_name')->first(fn (string $key): bool => $key === 'stripe');

        if ($gateway === null) {
            $this->markTestSkipped('Stripe is not active in this database.');
        }

        $seller = Seller::query()->findOrFail($this->wallet(totalEarning: 0, commissionDue: 40, collectedCash: 40));

        $this->withSession(['local' => 'en'])->actingAs($seller, 'seller')
            ->from(route('vendor.business-settings.withdraw.index'))
            ->post(route('vendor.business-settings.withdraw.pay-commission-due'), ['payment_method' => $gateway])
            ->assertRedirectContains('payment_id=')
            ->assertSessionHas(VendorCommissionDuePaymentService::SESSION_PENDING_GATEWAY_PAYMENT);

        $this->actingAs($seller, 'seller')
            ->get(route('vendor.business-settings.withdraw.index'))
            ->assertRedirect(route('vendor.business-settings.withdraw.index'))
            ->assertSessionMissing(VendorCommissionDuePaymentService::SESSION_PENDING_GATEWAY_PAYMENT);

        $this->actingAs($seller, 'seller')
            ->get(route('vendor.business-settings.withdraw.index'))
            ->assertOk()
            ->assertSee('The payment was not completed');

        $this->actingAs($seller, 'seller')
            ->get(route('vendor.business-settings.withdraw.index'))
            ->assertOk()
            ->assertDontSee('The payment was not completed');
    }

    #[Test]
    public function the_admin_list_links_each_payment_to_its_details_page(): void
    {
        $this->applyHttpViewSettings();
        $sellerId = $this->wallet(totalEarning: 0, commissionDue: 75, collectedCash: 100);
        $this->submitOffline(sellerId: $sellerId, methodId: $this->offlineMethod());
        $paymentId = (int) DB::table('vendor_commission_due_payments')->where('seller_id', $sellerId)->value('id');

        $list = $this->actingAs($this->superAdmin(), 'admin')->withSession(['local' => 'en'])
            ->get(route('admin.people.vendors.commission-due-payments.index'));

        $list->assertOk();
        $list->assertSee(route('admin.people.vendors.commission-due-payments.view', ['id' => $paymentId]), false);
    }

    #[Test]
    public function the_admin_details_page_shows_the_payment_and_its_review_actions(): void
    {
        $this->applyHttpViewSettings();
        $sellerId = $this->wallet(totalEarning: 0, commissionDue: 75, collectedCash: 100);
        $this->submitOffline(sellerId: $sellerId, methodId: $this->offlineMethod());
        $paymentId = (int) DB::table('vendor_commission_due_payments')->where('seller_id', $sellerId)->value('id');

        $response = $this->actingAs($this->superAdmin(), 'admin')->withSession(['local' => 'en'])
            ->get(route('admin.people.vendors.commission-due-payments.view', ['id' => $paymentId]));

        $response->assertOk();
        $response->assertSee('Commission due payment details');
        $response->assertSee('ACC-9');
        $response->assertSee('Sent');
        $response->assertSee(route('admin.people.vendors.commission-due-payments.approve', ['id' => $paymentId]), false);
        $response->assertSee('rejectCommissionDueModal-'.$paymentId, false);
    }

    #[Test]
    public function admin_vendor_details_shows_the_commission_figures_of_the_vendor_withdraw_page(): void
    {
        $this->applyHttpViewSettings();
        $sellerId = $this->wallet(totalEarning: 200, commissionDue: 95, collectedCash: 0);
        DB::table('seller_wallets')->where('seller_id', $sellerId)->update(['commission_given' => 3343.63]);
        $this->app->instance(AuctionAccountSummaryProvider::class, new class extends NullAuctionAccountSummaryProvider
        {
            public function vendorWallet(int $sellerId): ?array
            {
                return ['auction_balance' => 0.0, 'commission_due' => 16.08, 'commission_paid_outside_vendor_wallet' => 114.62];
            }
        });

        $response = $this->actingAs($this->superAdmin(), 'admin')->withSession(['local' => 'en'])
            ->get(route('admin.people.vendors.view', ['id' => $sellerId]));

        $response->assertOk();
        $response->assertViewHas('walletSummary', fn (array $summary): bool => abs($summary['commissionDue'] - 111.08) < 0.0001
            && abs($summary['commissionGiven'] - 3458.25) < 0.0001);
    }

    #[Test]
    public function admin_vendor_details_shows_collected_cash_read_only_and_cash_cannot_be_collected(): void
    {
        $this->applyHttpViewSettings();
        $sellerId = $this->wallet(totalEarning: 200, commissionDue: 40, collectedCash: 500);

        $response = $this->actingAs($this->superAdmin(), 'admin')->withSession(['local' => 'en'])
            ->get(route('admin.people.vendors.view', ['id' => $sellerId]));

        $response->assertOk();
        $response->assertSee('Collected cash');
        $response->assertDontSee('collectVendorCashModal', false);
        $response->assertDontSee('Collect from vendor');
        $this->assertFalse(Route::has('admin.people.vendors.cash-collect'));

        $this->actingAs($this->superAdmin(), 'admin')
            ->post('admin/people/vendors/cash-collect/'.$sellerId, ['amount' => 100])
            ->assertNotFound();
        $this->assertWallet(sellerId: $sellerId, totalEarning: 200, commissionDue: 40, commissionGiven: 0, collectedCash: 500);
    }

    #[Test]
    public function admin_review_actions_answer_the_ajax_form_with_a_toast_message(): void
    {
        $sellerId = $this->wallet(totalEarning: 0, commissionDue: 75, collectedCash: 100);
        $this->submitOffline(sellerId: $sellerId, methodId: $this->offlineMethod());
        $paymentId = (int) DB::table('vendor_commission_due_payments')->where('seller_id', $sellerId)->value('id');

        $this->actingAs($this->superAdmin(), 'admin')
            ->post(route('admin.people.vendors.commission-due-payments.reject', ['id' => $paymentId]), ['rejection_note' => 'wrong account'])
            ->assertOk()
            ->assertExactJson(['message' => 'Commission due payment rejected']);

        $this->actingAs($this->superAdmin(), 'admin')
            ->post(route('admin.people.vendors.commission-due-payments.approve', ['id' => $paymentId]))
            ->assertOk()
            ->assertExactJson(['error' => 'This payment is no longer waiting for approval']);

        $this->assertSame(VendorCommissionDuePaymentService::STATUS_REJECTED, DB::table('vendor_commission_due_payments')->where('id', $paymentId)->value('payment_status'));
        $this->assertEqualsWithDelta(75.0, (float) DB::table('seller_wallets')->where('seller_id', $sellerId)->value('commission_due'), 0.0001);
    }

    #[Test]
    public function the_admin_details_page_of_a_missing_payment_goes_back_to_the_list(): void
    {
        $this->applyHttpViewSettings();

        $this->actingAs($this->superAdmin(), 'admin')->withSession(['local' => 'en'])
            ->get(route('admin.people.vendors.commission-due-payments.view', ['id' => 99999999]))
            ->assertRedirect(route('admin.people.vendors.commission-due-payments.index'));
    }

    #[Test]
    public function a_gateway_is_offered_only_when_it_can_take_the_store_currency(): void
    {
        $service = app(VendorCommissionDuePaymentService::class);
        $this->pinBusinessSetting(type: 'currency_model', value: 'multi_currency');

        $this->setCurrencyStatus(code: 'BDT', status: 0);
        $this->assertNull($service->resolveGatewayCurrencyCode(paymentMethod: 'ssl_commerz', currentCurrencyCode: null, defaultCurrencyCode: 'USD'));
        $this->assertSame('USD', $service->resolveGatewayCurrencyCode(paymentMethod: 'stripe', currentCurrencyCode: 'USD', defaultCurrencyCode: 'USD'));

        $this->setCurrencyStatus(code: 'BDT', status: 1);
        $this->assertSame('BDT', $service->resolveGatewayCurrencyCode(paymentMethod: 'ssl_commerz', currentCurrencyCode: null, defaultCurrencyCode: 'USD'));

        $this->pinBusinessSetting(type: 'currency_model', value: 'single_currency');
        $this->assertNull($service->resolveGatewayCurrencyCode(paymentMethod: 'ssl_commerz', currentCurrencyCode: null, defaultCurrencyCode: 'USD'));
        $this->assertSame('USD', $service->resolveGatewayCurrencyCode(paymentMethod: 'stripe', currentCurrencyCode: null, defaultCurrencyCode: 'USD'));
    }

    #[Test]
    public function choosing_a_gateway_that_cannot_take_the_store_currency_warns_and_creates_no_payment(): void
    {
        $this->activateGateway(key: 'ssl_commerz');
        $this->pinBusinessSetting(type: 'currency_model', value: 'multi_currency');
        $this->setCurrencyStatus(code: 'BDT', status: 0);
        $sellerId = $this->wallet(totalEarning: 0, commissionDue: 40, collectedCash: 40);

        $this->withSession(['local' => 'en'])->actingAs(Seller::query()->findOrFail($sellerId), 'seller')
            ->from(route('vendor.business-settings.withdraw.index'))
            ->post(route('vendor.business-settings.withdraw.pay-commission-due'), ['payment_method' => 'ssl_commerz'])
            ->assertRedirect(route('vendor.business-settings.withdraw.index'));

        $this->assertSame(0, DB::table('payment_requests')->where(['payer_id' => $sellerId, 'attribute' => VendorCommissionDuePaymentService::PAYMENT_ATTRIBUTE])->count());
    }

    #[Test]
    public function the_app_learns_which_gateways_are_unusable_and_gets_a_422_for_one(): void
    {
        $this->activateGateway(key: 'ssl_commerz');
        $this->pinBusinessSetting(type: 'currency_model', value: 'multi_currency');
        $this->pinBusinessSetting(type: 'digital_payment', value: ['status' => 1]);
        $this->setCurrencyStatus(code: 'BDT', status: 0);
        $seller = $this->seller();
        $this->wallet(totalEarning: 0, commissionDue: 40, collectedCash: 40, sellerId: $seller['id']);

        $wallet = $this->getJson($this->url('seller/wallet'), $this->bearer($seller['token']));
        $sslCommerz = collect($wallet->json('content.data.commission_due_payment.payment_options.gateways'))->firstWhere('key', 'ssl_commerz');
        $this->assertFalse($sslCommerz['is_supported']);
        $this->assertSame(['BDT'], $sslCommerz['supported_currencies']);

        $pay = $this->postJson($this->url('seller/wallet/pay-commission-due'), ['payment_method' => 'ssl_commerz'], $this->bearer($seller['token']));

        $pay->assertStatus(422);
        $this->assertSame('commission_due_gateway_currency_unsupported_422', $pay->json('identical_code'));
    }

    private function activateGateway(string $key): void
    {
        DB::table('addon_settings')->where(['key_name' => $key, 'settings_type' => 'payment_config'])->update(['is_active' => 1]);
        RequestMemo::flush();
    }

    private function setCurrencyStatus(string $code, int $status): void
    {
        DB::table('currencies')->where('code', $code)->update(['status' => $status]);
    }

    private function superAdmin(): Admin
    {
        return Admin::query()->where('admin_role_id', 1)->orderBy('id')->first()
            ?? Admin::query()->findOrFail(DB::table('admins')->insertGetId([
                'name' => 'Commission Due Admin', 'email' => 'commission.due.admin@example.test', 'password' => bcrypt('password'),
                'admin_role_id' => 1, 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]));
    }

    private function payFromBalance(int $sellerId): VendorCommissionDueBalancePaymentRequestedEvent
    {
        $payment = new VendorCommissionDueBalancePaymentRequestedEvent(sellerId: $sellerId);
        event($payment);

        return $payment;
    }

    private function submitOffline(int $sellerId, int $methodId): VendorCommissionDueOfflinePaymentRequestedEvent
    {
        $submission = new VendorCommissionDueOfflinePaymentRequestedEvent(sellerId: $sellerId, offlineMethodId: $methodId, input: ['account_number' => 'ACC-9', 'payment_note' => 'Sent']);
        event($submission);

        return $submission;
    }

    private function approve(int $sellerId, int $paymentId, float $orderAmount): VendorCommissionDuePaymentReceivedEvent
    {
        $approval = new VendorCommissionDuePaymentReceivedEvent(
            sellerId: $sellerId,
            orderAmount: $orderAmount,
            auctionAmount: 0,
            paymentMethod: VendorCommissionDuePaymentService::METHOD_OFFLINE,
            offlinePaymentId: $paymentId,
            reviewedBy: 1,
        );
        event($approval);

        return $approval;
    }

    private function gatewayPaymentData(int $sellerId, float $orderAmount, string $requestId): array
    {
        return [
            'id' => $requestId,
            'is_paid' => 1,
            'payer_id' => $sellerId,
            'payment_amount' => $orderAmount,
            'payment_method' => 'ssl_commerz',
            'transaction_id' => 'txn-'.$requestId,
            'additional_data' => json_encode(['seller_id' => $sellerId, 'base_amount' => $orderAmount, 'order_amount' => $orderAmount, 'auction_amount' => 0]),
        ];
    }

    private function seller(): array
    {
        return $this->seedApiSeller(['auth_token' => 'commissiondueseller'.str_pad((string) ++self::$tokenBatch, 20, '0', STR_PAD_LEFT)]);
    }

    private function wallet(float $totalEarning, float $commissionDue, float $collectedCash, ?int $sellerId = null): int
    {
        $sellerId ??= (int) $this->seller()['id'];

        DB::table('seller_wallets')->updateOrInsert(['seller_id' => $sellerId], [
            'total_earning' => $totalEarning, 'withdrawn' => 0, 'commission_given' => 0, 'commission_due' => $commissionDue, 'pending_withdraw' => 0,
            'delivery_charge_earned' => 0, 'collected_cash' => $collectedCash, 'total_tax_collected' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $sellerId;
    }

    private function assertWallet(int $sellerId, float $totalEarning, float $commissionDue, float $commissionGiven, float $collectedCash): void
    {
        $wallet = DB::table('seller_wallets')->where('seller_id', $sellerId)->first();

        $this->assertEqualsWithDelta($totalEarning, (float) $wallet->total_earning, 0.0001);
        $this->assertEqualsWithDelta($commissionDue, (float) $wallet->commission_due, 0.0001);
        $this->assertEqualsWithDelta($commissionGiven, (float) $wallet->commission_given, 0.0001);
        $this->assertEqualsWithDelta($collectedCash, (float) $wallet->collected_cash, 0.0001);
    }

    private function offlineMethod(): int
    {
        return DB::table('offline_payment_methods')->insertGetId([
            'method_name' => 'Commission due bank '.uniqid(),
            'method_fields' => json_encode([['input_name' => 'bank_account', 'input_data' => '001-22']]),
            'method_informations' => json_encode([['customer_input' => 'account_number', 'customer_placeholder' => 'Account', 'is_required' => 1]]),
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function journalLines(string $key): array
    {
        return DB::table('ledger_entries')
            ->join('ledger_journals', 'ledger_journals.id', '=', 'ledger_entries.journal_id')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_entries.account_id')
            ->where('ledger_journals.idempotency_key', $key)
            ->orderBy('ledger_entries.line_no')
            ->get(['ledger_accounts.code', 'ledger_entries.debit', 'ledger_entries.credit', 'ledger_entries.party_type', 'ledger_entries.party_id'])
            ->map(fn (object $line): array => [$line->code, (float) $line->debit, (float) $line->credit, $line->party_type, $line->party_id])
            ->all();
    }
}

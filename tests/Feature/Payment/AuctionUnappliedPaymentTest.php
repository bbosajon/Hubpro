<?php

namespace Tests\Feature\Payment;

use App\Models\PaymentRequest;
use App\Services\New\PaymentRequestService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Modules\Auction\app\Events\AuctionClaimPaymentReceivedEvent;
use Modules\Auction\app\Events\AuctionCommissionPaymentReceivedEvent;
use Modules\Auction\app\Events\AuctionEntryFeePaymentReceivedEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AuctionUnappliedPaymentTest extends TestCase
{
    use DatabaseTransactions;

    private const ADDON_STATUS_MEMO_KEY = 'module:addon-published-status:Auction';

    protected function setUp(): void
    {
        parent::setUp();

        RequestMemo::flush();
        Event::fake([
            AuctionClaimPaymentReceivedEvent::class,
            AuctionEntryFeePaymentReceivedEvent::class,
            AuctionCommissionPaymentReceivedEvent::class,
        ]);
        Log::spy();
    }

    protected function tearDown(): void
    {
        RequestMemo::flush();

        parent::tearDown();
    }

    public static function hooksWithMissingReferences(): array
    {
        return [
            'claim without a winning bid' => ['auction_claim_payment_success', ['auction_product_id' => 10]],
            'entry fee without an auction' => ['auction_entry_fee_success', []],
            'commission without an auction' => ['auction_commission_payment_success', []],
        ];
    }

    #[Test]
    #[DataProvider('hooksWithMissingReferences')]
    public function a_captured_payment_missing_its_auction_reference_is_flagged_and_logged(string $hook, array $additionalData): void
    {
        $this->publishAuctionAddon(isPublished: true);
        $paymentRequest = $this->paymentRequest(hook: $hook, additionalData: $additionalData, isPaid: true);

        $hook($paymentRequest);

        $this->assertSame(PaymentRequestService::UNAPPLIED_MISSING_REFERENCE, $paymentRequest->fresh()->unapplied_reason);
        Log::shouldHaveReceived('error')->once();
    }

    #[Test]
    public function a_captured_payment_arriving_while_the_auction_addon_is_unpublished_is_flagged_and_logged(): void
    {
        $this->publishAuctionAddon(isPublished: false);
        $paymentRequest = $this->paymentRequest(
            hook: 'auction_claim_payment_success',
            additionalData: ['auction_product_id' => 10, 'winning_bid_id' => 20],
            isPaid: true,
        );

        auction_claim_payment_success($paymentRequest);

        $this->assertSame(PaymentRequestService::UNAPPLIED_ADDON_UNPUBLISHED, $paymentRequest->fresh()->unapplied_reason);
        Event::assertNotDispatched(AuctionClaimPaymentReceivedEvent::class);
        Log::shouldHaveReceived('error')->once();
    }

    #[Test]
    public function an_uncaptured_payment_is_not_flagged(): void
    {
        $this->publishAuctionAddon(isPublished: false);
        $paymentRequest = $this->paymentRequest(hook: 'auction_claim_payment_success', additionalData: [], isPaid: false);

        auction_claim_payment_success($paymentRequest);

        $this->assertNull($paymentRequest->fresh()->unapplied_reason);
        Log::shouldNotHaveReceived('error');
    }

    #[Test]
    public function a_payment_with_its_references_is_dispatched_and_not_flagged(): void
    {
        $this->publishAuctionAddon(isPublished: true);
        $paymentRequest = $this->paymentRequest(
            hook: 'auction_claim_payment_success',
            additionalData: ['auction_product_id' => 10, 'winning_bid_id' => 20, 'base_amount' => 50],
            isPaid: true,
        );

        auction_claim_payment_success($paymentRequest);

        $this->assertNull($paymentRequest->fresh()->unapplied_reason);
        Event::assertDispatchedTimes(AuctionClaimPaymentReceivedEvent::class, 1);
    }

    private function publishAuctionAddon(bool $isPublished): void
    {
        RequestMemo::forget(self::ADDON_STATUS_MEMO_KEY);
        RequestMemo::remember(self::ADDON_STATUS_MEMO_KEY, fn (): int => $isPublished ? 1 : 0);
    }

    private function paymentRequest(string $hook, array $additionalData, bool $isPaid): PaymentRequest
    {
        $id = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $id,
            'payer_id' => '7',
            'payment_amount' => 50,
            'success_hook' => $hook,
            'failure_hook' => str_replace('_success', '_fail', $hook),
            'transaction_id' => 'unapplied-'.$id,
            'currency_code' => 'USD',
            'payment_method' => 'stripe',
            'additional_data' => json_encode($additionalData),
            'is_paid' => $isPaid ? 1 : 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return PaymentRequest::query()->findOrFail($id);
    }
}

<?php

namespace Tests\Feature\Auction;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Modules\Auction\app\Enums\AuctionNotificationKey;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\DeliveryStatus;
use Modules\Auction\app\Events\AuctionDeliveryStatusChangedEvent;
use Modules\Auction\app\Listeners\AuctionDeliveryStatusChangedListener;
use Modules\Auction\app\Models\AuctionEditHistory;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\ProductService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class DeliveryStatusNotificationTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    #[Test]
    public function a_queued_notice_names_the_status_that_was_set_even_after_the_auction_moved_on(): void
    {
        Http::fake();
        $winnerId = $this->actingAsApiCustomer();
        $auction = $this->seedAuction([
            'start_time' => now()->subDays(2),
            'end_time' => now()->subDay(),
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            'winner_user_id' => $winnerId,
            'delivery_status' => DeliveryStatus::ON_THE_WAY,
        ]);

        app(AuctionDeliveryStatusChangedListener::class)->handle(new AuctionDeliveryStatusChangedEvent(
            auctionProduct: AuctionProduct::query()->find($auction->id),
            deliveryStatus: DeliveryStatus::READY_TO_DELIVERY,
        ));

        $this->assertSame(
            [AuctionNotificationKey::DELIVERY_READY],
            DB::table('auction_notifications')->where('auction_product_id', $auction->id)->where('receiver_id', $winnerId)->pluck('type')->all(),
        );
    }

    #[Test]
    public function the_status_change_event_carries_the_status_that_was_set(): void
    {
        Event::fake([AuctionDeliveryStatusChangedEvent::class]);
        $winnerId = $this->actingAsApiCustomer();
        $auction = $this->seedAuction([
            'start_time' => now()->subDays(2),
            'end_time' => now()->subDay(),
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            'winner_user_id' => $winnerId,
        ]);
        DB::table('auction_transactions')->insert([
            'auction_product_id' => $auction->id,
            'user_id' => $winnerId,
            'type' => 'auction_payment',
            'amount' => 100,
            'payment_method' => 'wallet',
            'payment_status' => 'paid',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $outcome = app(ProductService::class)->updateDeliveryStatus(params: ['id' => $auction->id], deliveryStatus: DeliveryStatus::READY_TO_DELIVERY, adminId: 1);

        $this->assertSame(ProductService::OUTCOME_OK, $outcome);
        Event::assertDispatched(
            AuctionDeliveryStatusChangedEvent::class,
            fn (AuctionDeliveryStatusChangedEvent $event): bool => $event->auctionProduct->id === $auction->id
                && $event->deliveryStatus === DeliveryStatus::READY_TO_DELIVERY,
        );
    }

    #[Test]
    public function choosing_the_current_status_again_changes_nothing_and_notifies_nobody(): void
    {
        Event::fake([AuctionDeliveryStatusChangedEvent::class]);
        $auction = $this->claimedAuction(paymentMethod: 'wallet', paymentStatus: 'paid');
        $service = app(ProductService::class);

        $service->updateDeliveryStatus(params: ['id' => $auction->id], deliveryStatus: DeliveryStatus::READY_TO_DELIVERY, adminId: 1);
        $repeated = $service->updateDeliveryStatus(params: ['id' => $auction->id], deliveryStatus: DeliveryStatus::READY_TO_DELIVERY, adminId: 1);

        $this->assertSame(ProductService::OUTCOME_OK, $repeated);
        Event::assertDispatchedTimes(AuctionDeliveryStatusChangedEvent::class, 1);
        $this->assertSame(1, DB::table('auction_edit_histories')->where('auction_product_id', $auction->id)->where('type', AuctionEditHistory::TYPE_DELIVERY_READY)->count());
    }

    #[Test]
    public function delivered_again_still_settles_an_unpaid_cash_on_delivery_claim(): void
    {
        Event::fake([AuctionDeliveryStatusChangedEvent::class]);
        $auction = $this->claimedAuction(paymentMethod: 'cash_on_delivery', paymentStatus: 'unpaid', deliveryStatus: DeliveryStatus::DELIVERED);

        $outcome = app(ProductService::class)->updateDeliveryStatus(params: ['id' => $auction->id], deliveryStatus: DeliveryStatus::DELIVERED, adminId: 1);

        $this->assertSame(ProductService::OUTCOME_OK, $outcome);
        $this->assertSame('paid', DB::table('auction_transactions')->where('auction_product_id', $auction->id)->value('payment_status'));
        Event::assertNotDispatched(AuctionDeliveryStatusChangedEvent::class);
    }

    private function claimedAuction(string $paymentMethod, string $paymentStatus, ?string $deliveryStatus = null): object
    {
        $winnerId = $this->actingAsApiCustomer();
        $auction = $this->seedAuction([
            'start_time' => now()->subDays(2),
            'end_time' => now()->subDay(),
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            'winner_user_id' => $winnerId,
            'delivery_status' => $deliveryStatus,
        ]);
        DB::table('auction_transactions')->insert([
            'auction_product_id' => $auction->id,
            'user_id' => $winnerId,
            'type' => 'auction_payment',
            'amount' => 100,
            'payment_method' => $paymentMethod,
            'payment_status' => $paymentStatus,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $auction;
    }
}

<?php

namespace Tests\Feature\Events;

use App\Events\AddFundToWalletEvent;
use App\Events\AdminPasswordResetEvent;
use App\Events\AnalyticsAuctionEntryFeeRequestedEvent;
use App\Events\AnalyticsAuctionOrderFiguresRequestedEvent;
use App\Events\AnalyticsAuctionProductFiguresRequestedEvent;
use App\Events\AnalyticsCustomerTaxRequestedEvent;
use App\Events\AnalyticsModuleFiguresRequestedEvent;
use App\Events\AnalyticsParticipantSalesRequestedEvent;
use App\Events\AppCacheWarmRequestedEvent;
use App\Events\CashCollectEvent;
use App\Events\ChattingEvent;
use App\Events\CheckoutCartStateRequestedEvent;
use App\Events\CheckoutOrdersPlacingEvent;
use App\Events\CustomerBlockedEvent;
use App\Events\CustomerRegisteredViaReferralEvent;
use App\Events\CustomerRegistrationEvent;
use App\Events\CustomerStatusUpdateEvent;
use App\Events\CustomerVerificationOtpRequestedEvent;
use App\Events\CustomerWalletCreditRequestedEvent;
use App\Events\CustomerWalletDebitRequestedEvent;
use App\Events\DeliveryManCashCollectedEvent;
use App\Events\DeliveryManEarningSettledEvent;
use App\Events\DeliverymanPasswordResetEvent;
use App\Events\DigitalProductDownloadEvent;
use App\Events\DigitalProductFileReleasedEvent;
use App\Events\DigitalProductOtpVerificationEvent;
use App\Events\EmailVerificationEvent;
use App\Events\LedgerBackfillBatchRequestedEvent;
use App\Events\LedgerJournalsBackfilledEvent;
use App\Events\LoyaltyPointConversionRequestedEvent;
use App\Events\MaintenanceModeNotificationEvent;
use App\Events\OrderClosedWithoutDeliveryEvent;
use App\Events\OrderedCartClearingEvent;
use App\Events\OrderEditDuePaymentEvent;
use App\Events\OrderEditDueWalletPaymentRequestedEvent;
use App\Events\OrderEditEvent;
use App\Events\OrderEditReturnPaymentEvent;
use App\Events\OrderEditReturnRequestedEvent;
use App\Events\OrderFiguresChangedEvent;
use App\Events\OrderLinePromotionsRequestedEvent;
use App\Events\OrderPaymentReceivedEvent;
use App\Events\OrderPlacedEvent;
use App\Events\OrderSettlementRequestedEvent;
use App\Events\OrderStatusEvent;
use App\Events\OtpSmsEvent;
use App\Events\PasswordResetEvent;
use App\Events\ProductFacetsChangedEvent;
use App\Events\ProductPortfolioChangedEvent;
use App\Events\ProductRequestStatusUpdateEvent;
use App\Events\RefundEvent;
use App\Events\RefundRequestPlacementRequestedEvent;
use App\Events\RequestProductRestockEvent;
use App\Events\RestockProductNotificationEvent;
use App\Events\RestockRequestedEvent as RetailRestockRequestedEvent;
use App\Events\StockClearanceOfferChangedEvent;
use App\Events\VendorCommissionDueBalancePaymentRequestedEvent;
use App\Events\VendorCommissionDueOfflinePaymentRequestedEvent;
use App\Events\VendorCommissionDuePayableRequestedEvent;
use App\Events\VendorCommissionDuePaymentReceivedEvent;
use App\Events\VendorOrderPlacedEvent;
use App\Events\VendorOrderPlacingEvent;
use App\Events\VendorOrderTransactionEvent;
use App\Events\VendorRegistrationEvent;
use App\Events\WalletTransactionRecordedEvent;
use App\Events\WishlistChangedEvent;
use App\Events\WithdrawStatusUpdateEvent;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Modules\Auction\app\Events\AuctionApprovedEvent;
use Modules\Auction\app\Events\AuctionClaimExpiredEvent;
use Modules\Auction\app\Events\AuctionClaimPaymentReceivedEvent;
use Modules\Auction\app\Events\AuctionClaimPaymentStatusUpdateRequestedEvent;
use Modules\Auction\app\Events\AuctionClaimPaymentVerifiedEvent;
use Modules\Auction\app\Events\AuctionClaimRequestedEvent;
use Modules\Auction\app\Events\AuctionClaimSubmittedEvent;
use Modules\Auction\app\Events\AuctionCommissionDueBalancePaymentRequestedEvent;
use Modules\Auction\app\Events\AuctionCommissionDueOfflinePaymentRequestedEvent;
use Modules\Auction\app\Events\AuctionCommissionDuePaymentReceivedEvent;
use Modules\Auction\app\Events\AuctionCommissionOfflineApprovalRequestedEvent;
use Modules\Auction\app\Events\AuctionCommissionOfflinePaymentRequestedEvent;
use Modules\Auction\app\Events\AuctionCommissionOfflineRejectionRequestedEvent;
use Modules\Auction\app\Events\AuctionCommissionPaymentReceivedEvent;
use Modules\Auction\app\Events\AuctionCommissionPaymentVerifiedEvent;
use Modules\Auction\app\Events\AuctionCommissionSubmittedEvent;
use Modules\Auction\app\Events\AuctionCommissionWalletPaymentRequestedEvent;
use Modules\Auction\app\Events\AuctionDeliveryStatusChangedEvent;
use Modules\Auction\app\Events\AuctionDeniedEvent;
use Modules\Auction\app\Events\AuctionEntryFeeOfflinePaymentRequestedEvent;
use Modules\Auction\app\Events\AuctionEntryFeePaymentReceivedEvent;
use Modules\Auction\app\Events\AuctionEntryFeeWalletPaymentRequestedEvent;
use Modules\Auction\app\Events\AuctionExpiredEvent;
use Modules\Auction\app\Events\AuctionItemClaimedEvent;
use Modules\Auction\app\Events\AuctionNewBidPlacedEvent;
use Modules\Auction\app\Events\AuctionNewParticipationEvent;
use Modules\Auction\app\Events\AuctionNextBidderEligibleEvent;
use Modules\Auction\app\Events\AuctionParticipationPaymentVerifiedEvent;
use Modules\Auction\app\Events\AuctionPaymentRefundDueEvent;
use Modules\Auction\app\Events\AuctionPaymentRefundRecordedEvent;
use Modules\Auction\app\Events\AuctionRefundedToWalletEvent;
use Modules\Auction\app\Events\AuctionRefundToWalletRequestedEvent;
use Modules\Auction\app\Events\AuctionWalletAdjustmentRequestedEvent;
use Modules\Auction\app\Events\AuctionWalletCreditRequestedEvent;
use Modules\Auction\app\Events\AuctionWalletWithdrawRequestedEvent;
use Modules\Auction\app\Events\AuctionWalletWithdrawStatusChangedEvent;
use Modules\Auction\app\Events\AuctionWalletWithdrawSubmittedEvent;
use Modules\Auction\app\Events\AuctionWentLiveEvent;
use Modules\Auction\app\Events\AuctionWithdrawalStatusChangedEvent;
use Modules\Courier\app\Events\ShipmentDispatched;
use Modules\Courier\app\Events\ShipmentStatusUpdated;
use Modules\Wholesale\app\Events\CampaignDiscountRangeChangedEvent;
use Modules\Wholesale\app\Events\CampaignShopReviewedEvent;
use Modules\Wholesale\app\Events\CartGroupShippingMethodUpdatingEvent;
use Modules\Wholesale\app\Events\CheckoutAddressFormOptionsRequestedEvent;
use Modules\Wholesale\app\Events\CheckoutAddressResolvingEvent;
use Modules\Wholesale\app\Events\CheckoutCouponDiscountRequestedEvent;
use Modules\Wholesale\app\Events\CheckoutPaymentMethodsRequestedEvent;
use Modules\Wholesale\app\Events\CheckoutPlacementFailureRequestedEvent;
use Modules\Wholesale\app\Events\CheckoutPlacementLookupsRequestedEvent;
use Modules\Wholesale\app\Events\CheckoutStateRequestedEvent;
use Modules\Wholesale\app\Events\CheckoutVendorCartsRequestedEvent;
use Modules\Wholesale\app\Events\DigitalPaymentLinkRequestedEvent;
use Modules\Wholesale\app\Events\DigitalPaymentOrderNotPlacedEvent;
use Modules\Wholesale\app\Events\DigitalPaymentOrdersPlacingEvent;
use Modules\Wholesale\app\Events\DigitalPaymentReceivedEvent;
use Modules\Wholesale\app\Events\OrderDeliveredEvent;
use Modules\Wholesale\app\Events\OrderStatusChangedEvent;
use Modules\Wholesale\app\Events\OrderStatusChangingEvent;
use Modules\Wholesale\app\Events\ProductCampaignDiscountChangedEvent;
use Modules\Wholesale\app\Events\ProductReviewSubmittedEvent;
use Modules\Wholesale\app\Events\ProductStockChangedEvent;
use Modules\Wholesale\app\Events\ReorderPlanRequestedEvent;
use Modules\Wholesale\app\Events\RestockRequestedEvent;
use Tests\TestCase;

class ListenerRegistrationTest extends TestCase
{
    private const EVENT_DIRECTORIES = [
        'app/Events' => 'App\Events',
        'Modules/Wholesale/app/Events' => 'Modules\Wholesale\app\Events',
        'Modules/Auction/app/Events' => 'Modules\Auction\app\Events',
    ];

    private const EXPECTED_LISTENER_COUNTS = [
        AddFundToWalletEvent::class => 1,
        AdminPasswordResetEvent::class => 1,
        AnalyticsAuctionEntryFeeRequestedEvent::class => 1,
        AnalyticsAuctionOrderFiguresRequestedEvent::class => 1,
        AnalyticsAuctionProductFiguresRequestedEvent::class => 1,
        AnalyticsCustomerTaxRequestedEvent::class => 1,
        AnalyticsModuleFiguresRequestedEvent::class => 2,
        AnalyticsParticipantSalesRequestedEvent::class => 1,
        AppCacheWarmRequestedEvent::class => 4,
        CashCollectEvent::class => 1,
        ChattingEvent::class => 1,
        CheckoutCartStateRequestedEvent::class => 1,
        CheckoutOrdersPlacingEvent::class => 1,
        CustomerRegisteredViaReferralEvent::class => 1,
        CustomerBlockedEvent::class => 1,
        CustomerRegistrationEvent::class => 1,
        CustomerStatusUpdateEvent::class => 1,
        CustomerVerificationOtpRequestedEvent::class => 1,
        CustomerWalletCreditRequestedEvent::class => 1,
        CustomerWalletDebitRequestedEvent::class => 1,
        DeliveryManCashCollectedEvent::class => 1,
        DeliveryManEarningSettledEvent::class => 1,
        DeliverymanPasswordResetEvent::class => 1,
        DigitalProductDownloadEvent::class => 1,
        DigitalProductFileReleasedEvent::class => 1,
        DigitalProductOtpVerificationEvent::class => 1,
        EmailVerificationEvent::class => 1,
        LedgerBackfillBatchRequestedEvent::class => 2,
        LedgerJournalsBackfilledEvent::class => 3,
        LoyaltyPointConversionRequestedEvent::class => 1,
        MaintenanceModeNotificationEvent::class => 1,
        OrderClosedWithoutDeliveryEvent::class => 1,
        OrderEditDuePaymentEvent::class => 1,
        OrderEditDueWalletPaymentRequestedEvent::class => 1,
        OrderEditEvent::class => 1,
        OrderEditReturnPaymentEvent::class => 1,
        OrderEditReturnRequestedEvent::class => 1,
        OrderFiguresChangedEvent::class => 1,
        OrderLinePromotionsRequestedEvent::class => 2,
        OrderPaymentReceivedEvent::class => 1,
        OrderPlacedEvent::class => 1,
        OrderSettlementRequestedEvent::class => 1,
        \App\Events\OrderDeliveredEvent::class => 4,
        \App\Events\OrderStatusChangedEvent::class => 3,
        \App\Events\OrderStatusChangingEvent::class => 2,
        OrderStatusEvent::class => 1,
        OrderedCartClearingEvent::class => 1,
        OtpSmsEvent::class => 1,
        PasswordResetEvent::class => 1,
        ProductFacetsChangedEvent::class => 1,
        ProductPortfolioChangedEvent::class => 1,
        ProductRequestStatusUpdateEvent::class => 1,
        RefundEvent::class => 1,
        RefundRequestPlacementRequestedEvent::class => 1,
        RequestProductRestockEvent::class => 1,
        RetailRestockRequestedEvent::class => 1,
        StockClearanceOfferChangedEvent::class => 1,
        VendorCommissionDueBalancePaymentRequestedEvent::class => 1,
        VendorCommissionDueOfflinePaymentRequestedEvent::class => 1,
        VendorCommissionDuePayableRequestedEvent::class => 1,
        VendorCommissionDuePaymentReceivedEvent::class => 1,
        RestockProductNotificationEvent::class => 1,
        VendorOrderPlacedEvent::class => 3,
        VendorOrderPlacingEvent::class => 1,
        VendorOrderTransactionEvent::class => 2,
        VendorRegistrationEvent::class => 1,
        WalletTransactionRecordedEvent::class => 1,
        WishlistChangedEvent::class => 1,
        WithdrawStatusUpdateEvent::class => 1,
        CampaignDiscountRangeChangedEvent::class => 1,
        CampaignShopReviewedEvent::class => 1,
        CartGroupShippingMethodUpdatingEvent::class => 1,
        CheckoutAddressFormOptionsRequestedEvent::class => 1,
        CheckoutAddressResolvingEvent::class => 1,
        CheckoutCouponDiscountRequestedEvent::class => 1,
        \Modules\Wholesale\app\Events\CheckoutOrdersPlacingEvent::class => 1,
        CheckoutPaymentMethodsRequestedEvent::class => 1,
        CheckoutPlacementFailureRequestedEvent::class => 1,
        CheckoutPlacementLookupsRequestedEvent::class => 1,
        CheckoutStateRequestedEvent::class => 1,
        CheckoutVendorCartsRequestedEvent::class => 1,
        DigitalPaymentLinkRequestedEvent::class => 1,
        DigitalPaymentOrderNotPlacedEvent::class => 1,
        DigitalPaymentOrdersPlacingEvent::class => 1,
        DigitalPaymentReceivedEvent::class => 1,
        OrderDeliveredEvent::class => 4,
        OrderStatusChangedEvent::class => 3,
        OrderStatusChangingEvent::class => 1,
        \Modules\Wholesale\app\Events\OrderedCartClearingEvent::class => 1,
        ProductCampaignDiscountChangedEvent::class => 1,
        ProductReviewSubmittedEvent::class => 1,
        ProductStockChangedEvent::class => 1,
        ReorderPlanRequestedEvent::class => 1,
        RestockRequestedEvent::class => 1,
        \Modules\Wholesale\app\Events\VendorOrderPlacedEvent::class => 2,
        \Modules\Wholesale\app\Events\VendorOrderPlacingEvent::class => 1,
        \Modules\Wholesale\app\Events\VendorOrderTransactionEvent::class => 2,
        AuctionApprovedEvent::class => 1,
        AuctionClaimPaymentReceivedEvent::class => 1,
        AuctionClaimPaymentStatusUpdateRequestedEvent::class => 1,
        AuctionClaimRequestedEvent::class => 1,
        AuctionCommissionWalletPaymentRequestedEvent::class => 1,
        AuctionCommissionPaymentReceivedEvent::class => 1,
        AuctionCommissionOfflinePaymentRequestedEvent::class => 1,
        AuctionCommissionOfflineApprovalRequestedEvent::class => 1,
        AuctionCommissionOfflineRejectionRequestedEvent::class => 1,
        AuctionEntryFeePaymentReceivedEvent::class => 1,
        AuctionEntryFeeOfflinePaymentRequestedEvent::class => 1,
        AuctionEntryFeeWalletPaymentRequestedEvent::class => 1,
        AuctionPaymentRefundDueEvent::class => 2,
        AuctionPaymentRefundRecordedEvent::class => 1,
        AuctionRefundToWalletRequestedEvent::class => 1,
        AuctionRefundedToWalletEvent::class => 1,
        AuctionClaimExpiredEvent::class => 1,
        AuctionClaimPaymentVerifiedEvent::class => 1,
        AuctionClaimSubmittedEvent::class => 1,
        AuctionCommissionPaymentVerifiedEvent::class => 1,
        AuctionCommissionSubmittedEvent::class => 1,
        AuctionDeliveryStatusChangedEvent::class => 1,
        AuctionDeniedEvent::class => 1,
        AuctionExpiredEvent::class => 1,
        AuctionItemClaimedEvent::class => 1,
        AuctionNewBidPlacedEvent::class => 1,
        AuctionNewParticipationEvent::class => 1,
        AuctionNextBidderEligibleEvent::class => 1,
        AuctionParticipationPaymentVerifiedEvent::class => 1,
        AuctionWentLiveEvent::class => 1,
        AuctionWalletAdjustmentRequestedEvent::class => 1,
        AuctionWalletCreditRequestedEvent::class => 1,
        AuctionWalletWithdrawRequestedEvent::class => 1,
        AuctionWalletWithdrawStatusChangedEvent::class => 1,
        AuctionWalletWithdrawSubmittedEvent::class => 1,
        AuctionCommissionDueBalancePaymentRequestedEvent::class => 1,
        AuctionCommissionDueOfflinePaymentRequestedEvent::class => 1,
        AuctionCommissionDuePaymentReceivedEvent::class => 1,
        AuctionWithdrawalStatusChangedEvent::class => 1,
    ];

    public function test_every_event_has_its_expected_listener_count(): void
    {
        $registered = app('events')->getRawListeners();
        $actual = [];

        foreach ($this->discoverEventClasses() as $eventClass) {
            $actual[$eventClass] = count($registered[$eventClass] ?? []);
        }

        ksort($actual);

        $expected = self::EXPECTED_LISTENER_COUNTS;
        ksort($expected);

        $this->assertSame($expected, $actual);
    }

    public function test_registered_event_has_exactly_one_listener(): void
    {
        $listeners = app('events')->getRawListeners()[Registered::class] ?? [];

        $this->assertSame([SendEmailVerificationNotification::class], $listeners);
    }

    public function test_courier_listeners_are_registered(): void
    {
        $registered = app('events')->getRawListeners();

        $this->assertNotEmpty($registered[ShipmentStatusUpdated::class] ?? []);
        $this->assertNotEmpty($registered[ShipmentDispatched::class] ?? []);
    }

    private function discoverEventClasses(): array
    {
        $eventClasses = [];

        foreach (self::EVENT_DIRECTORIES as $directory => $namespace) {
            foreach (glob(base_path($directory).'/*.php') as $file) {
                $eventClasses[] = $namespace.'\\'.basename($file, '.php');
            }
        }

        return $eventClasses;
    }
}

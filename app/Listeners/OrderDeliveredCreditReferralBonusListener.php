<?php

namespace App\Listeners;

use App\Events\OrderDeliveredEvent;
use App\Services\New\CustomerService;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\OrderService;
use App\Services\New\ReferralCustomerService;
use App\Services\New\WalletTransactionService;
use Illuminate\Database\Eloquent\Model;

class OrderDeliveredCreditReferralBonusListener
{
    private const SETTING_WALLET_STATUS = 'wallet_status';

    public function __construct(
        private readonly OrderService $orderService,
        private readonly ReferralCustomerService $referralCustomerService,
        private readonly CustomerService $customerService,
        private readonly WalletTransactionService $walletTransactionService,
        private readonly LedgerPostingService $ledgerPostingService,
    ) {}

    public function handle(OrderDeliveredEvent $event): void
    {
        $order = $event->order;

        $referredDelivery = $order['is_guest']
            ? ['notifies_promoter' => false, 'allows_referrer_bonus' => true]
            : $this->referralCustomerService->recordReferredCustomerDelivery(customerId: $order['customer_id']);

        $event->notifiesPromoter = $referredDelivery['notifies_promoter'];

        if ($referredDelivery['allows_referrer_bonus']) {
            $this->creditReferrer(order: $order->load('customer'));
        }
    }

    private function creditReferrer(Model $order): void
    {
        $referrerId = $this->referralCustomerService->getReferrerIdForFirstDeliveredOrder(
            order: $order,
            customerDeliveredPaidOrderCount: $this->orderService->count(filters: [
                'customer_id' => $order['customer_id'],
                'order_status' => OrderService::STATUS_DELIVERED,
                'payment_status' => OrderService::PAYMENT_STATUS_PAID,
            ]),
        );
        $referrer = $referrerId !== null && getWebConfig(name: self::SETTING_WALLET_STATUS) == 1 ? $this->customerService->findForWalletUpdate(id: $referrerId) : null;

        $referralEarningKey = $this->ledgerPostingService->walletTransactionKey(
            transactionId: $this->walletTransactionService->getReferralEarningTransactionId(referredCustomerId: $order['customer_id']),
        );

        if ($referrer === null || $this->ledgerPostingService->isPostedForUpdate(key: $referralEarningKey)) {
            return;
        }

        $earning = $this->walletTransactionService->recordReferralEarning(
            customerId: $referrer->id,
            referredCustomerId: $order['customer_id'],
            currentBalance: (float) $referrer->wallet_balance,
            amount: $this->referralCustomerService->getReferrerEarningAmount(referredCustomerId: $order['customer_id']),
        );

        if ($earning['postingResult'] === LedgerPostingService::RESULT_POSTED) {
            $this->customerService->applyWalletTransaction(id: $referrer->id, credit: (float) $earning['entry']['credit'], debit: (float) $earning['entry']['debit'], bonus: (float) $earning['entry']['admin_bonus']);
        }
    }
}

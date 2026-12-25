<?php

namespace App\Listeners;

use App\Events\OrderEditReturnRequestedEvent;
use App\Services\New\CustomerService;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\OrderEditHistoryService;
use App\Services\New\OrderService;
use App\Services\New\WalletTransactionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class OrderEditReturnListener
{
    private const WALLET_REFERENCE_ADD_WALLET_AMOUNT = 'add_wallet_amount';

    private const GUEST_CUSTOMER_PREFIX = 'guest:';

    public function __construct(
        private readonly OrderService $orderService,
        private readonly OrderEditHistoryService $orderEditHistoryService,
        private readonly CustomerService $customerService,
        private readonly WalletTransactionService $walletTransactionService,
        private readonly LedgerPostingService $ledgerPostingService,
    ) {}

    public function handle(OrderEditReturnRequestedEvent $event): void
    {
        DB::transaction(function () use ($event): void {
            $order = $this->orderService->lockForEditSettlement(id: $event->orderId);

            if ($order === null) {
                $event->refusalReason = OrderEditReturnRequestedEvent::REASON_ORDER_NOT_FOUND;

                return;
            }

            $latestEditHistory = $this->orderEditHistoryService->findLatestForOrder(orderId: $order['id']);
            $event->refusalReason = $this->orderService->getEditReturnSettlementBlocker(order: $order, latestEditHistory: $latestEditHistory)
                ?? ($this->orderService->matchesEditReturnAmount(order: $order, amount: $event->amount) ? null : OrderEditReturnRequestedEvent::REASON_AMOUNT_CHANGED)
                ?? $this->returnAmount(order: $order, latestEditHistory: $latestEditHistory, event: $event);
            $event->order = $event->refusalReason === null ? $order : null;
        });
    }

    private function returnAmount(Model $order, Model $latestEditHistory, OrderEditReturnRequestedEvent $event): ?string
    {
        $returnAmount = $order['edit_return_amount'];

        if ($event->paymentMethod === OrderEditHistoryService::RETURN_PAYMENT_METHOD_WALLET
            && ! $this->creditCustomerWallet(customerId: $order['customer_id'], amount: (float) $returnAmount)) {
            return OrderEditReturnRequestedEvent::REASON_WALLET_CREDIT_FAILED;
        }

        if ($event->paymentMethod !== OrderEditHistoryService::RETURN_PAYMENT_METHOD_WALLET) {
            $this->ledgerPostingService->postOrderEditAmountRefunded(edit: [
                'id' => $latestEditHistory['id'],
                'order_id' => $order['id'],
                'customer_id' => $order['is_guest'] ? self::GUEST_CUSTOMER_PREFIX.$order['customer_id'] : (string) $order['customer_id'],
                'amount' => (string) $returnAmount,
                'business_module' => $order['business_module'],
                'returned_at' => (string) now(),
                'payment_method' => $event->paymentMethod,
            ]);
        }

        $this->orderEditHistoryService->markReturnPaymentReturned(
            id: $latestEditHistory['id'],
            returnAmount: $returnAmount,
            paymentMethod: $event->paymentMethod,
            paymentNote: $event->paymentNote,
            editor: $event->editor,
        );
        $this->orderService->updateWhere(params: ['id' => $order['id']], data: [
            'order_amount' => $order['order_amount'] - $returnAmount,
            'edit_return_amount' => 0,
        ]);

        return null;
    }

    private function creditCustomerWallet(int|string $customerId, float $amount): bool
    {
        $customer = getWebConfig(name: 'wallet_status') == 1 ? $this->customerService->findForWalletUpdate(id: $customerId) : null;

        if ($customer === null) {
            return false;
        }

        $walletTransaction = $this->walletTransactionService->createWalletEntry(
            customerId: $customer->id,
            currentBalance: (float) $customer->wallet_balance,
            amount: $amount,
            transactionType: WalletTransactionService::TRANSACTION_TYPE_RETURN_ORDER_AMOUNT_BY_ADMIN,
            reference: self::WALLET_REFERENCE_ADD_WALLET_AMOUNT,
            paymentMethod: OrderEditHistoryService::RETURN_PAYMENT_METHOD_WALLET,
            isAmountInUsd: true,
        );

        return $walletTransaction !== null && $this->customerService->applyWalletTransaction(id: $customer->id, credit: (float) $walletTransaction->credit, debit: (float) $walletTransaction->debit, bonus: (float) $walletTransaction->admin_bonus);
    }
}

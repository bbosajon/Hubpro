<?php

namespace App\Listeners;

use App\Events\CustomerWalletDebitRequestedEvent;
use App\Events\OrderEditDueWalletPaymentRequestedEvent;
use App\Exceptions\InsufficientWalletBalanceException;
use App\Exceptions\WalletDisabledException;
use App\Services\New\CustomerService;
use App\Services\New\OrderEditHistoryService;
use App\Services\New\OrderService;
use App\Services\New\WalletTransactionService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class OrderEditDueWalletPaymentListener
{
    private const WALLET_REFERENCE_REDUCE_AMOUNT = 'reduce_wallet_amount';

    private const PAYMENT_METHOD_WALLET = 'wallet';

    public function __construct(
        private readonly OrderService $orderService,
        private readonly OrderEditHistoryService $orderEditHistoryService,
        private readonly CustomerService $customerService,
    ) {}

    public function handle(OrderEditDueWalletPaymentRequestedEvent $event): void
    {
        try {
            $event->failureReason = DB::transaction(fn (): ?string => $this->payFromWallet(orderId: $event->orderId, customerId: $event->customerId));
        } catch (InsufficientWalletBalanceException) {
            $event->failureReason = OrderService::REASON_INSUFFICIENT_WALLET_BALANCE;
        } catch (WalletDisabledException) {
            $event->failureReason = OrderService::REASON_WALLET_DISABLED;
        } catch (RuntimeException $exception) {
            report($exception);
            $event->failureReason = OrderService::REASON_WALLET_PAYMENT_FAILED;
        }
    }

    private function payFromWallet(int|string $orderId, int|string $customerId): ?string
    {
        $order = $this->orderService->lockForEditSettlement(id: $orderId);
        $order?->load('latestEditHistory');

        if ($order === null || (string) $order['customer_id'] !== (string) $customerId || $this->orderService->getCustomerDuePaymentBlocker(order: $order) !== null) {
            return OrderService::REASON_EDIT_DUE_NOT_PAYABLE;
        }

        $customer = $this->customerService->findForWalletUpdate(id: $customerId);

        if ($customer === null || ! $this->customerService->isWalletBalanceSufficient(walletBalance: (float) $customer->wallet_balance, payableAmount: (float) $order['edit_due_amount'])) {
            return OrderService::REASON_INSUFFICIENT_WALLET_BALANCE;
        }

        if ($this->orderEditHistoryService->markDuePaymentPaid(id: $order->latestEditHistory->id, paymentMethod: OrderEditHistoryService::DUE_PAYMENT_METHOD_WALLET) === 0) {
            throw new RuntimeException('Edit due wallet payment could not be recorded for order '.$order['id']);
        }

        $debit = new CustomerWalletDebitRequestedEvent(
            customerId: $customer->id,
            amount: (float) $order['edit_due_amount'],
            transactionType: WalletTransactionService::TRANSACTION_TYPE_DUE_PAYMENT_FOR_ORDER,
            reference: self::WALLET_REFERENCE_REDUCE_AMOUNT,
            paymentMethod: self::PAYMENT_METHOD_WALLET,
        );

        event($debit);

        if ($debit->walletTransaction === null) {
            throw $debit->failureException();
        }

        $this->orderService->settleEditDueAmount(order: $order);

        return null;
    }
}

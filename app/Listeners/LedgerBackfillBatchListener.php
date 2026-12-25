<?php

namespace App\Listeners;

use App\Events\LedgerBackfillBatchRequestedEvent;
use App\Observers\Ledger\DeliveryManTransactionLedgerObserver;
use App\Observers\Ledger\LoyaltyPointTransactionLedgerObserver;
use App\Observers\Ledger\OrderLedgerObserver;
use App\Observers\Ledger\RefundRequestLedgerObserver;
use App\Observers\Ledger\WalletTransactionLedgerObserver;
use App\Observers\Ledger\WithdrawRequestLedgerObserver;
use App\Services\New\DeliveryManTransactionService;
use App\Services\New\LoyaltyPointTransactionService;
use App\Services\New\OrderService;
use App\Services\New\RefundRequestService;
use App\Services\New\ShopService;
use App\Services\New\WalletTransactionService;
use App\Services\New\WithdrawRequestService;
use Illuminate\Database\Eloquent\Model;

class LedgerBackfillBatchListener
{
    public const SOURCE_TABLES = [
        'orders' => 'orders',
        'refunds' => 'refund_requests',
        'payouts' => 'withdraw_requests',
        'cash' => 'delivery_man_transactions',
        'wallet' => 'wallet_transactions',
        'loyalty' => 'loyalty_point_transactions',
    ];

    private ?array $shopIds = null;

    public function __construct(
        private readonly OrderService $orderService,
        private readonly RefundRequestService $refundRequestService,
        private readonly WithdrawRequestService $withdrawRequestService,
        private readonly DeliveryManTransactionService $deliveryManTransactionService,
        private readonly WalletTransactionService $walletTransactionService,
        private readonly LoyaltyPointTransactionService $loyaltyPointTransactionService,
        private readonly ShopService $shopService,
        private readonly OrderLedgerObserver $orderLedgerObserver,
        private readonly RefundRequestLedgerObserver $refundRequestLedgerObserver,
        private readonly WithdrawRequestLedgerObserver $withdrawRequestLedgerObserver,
        private readonly DeliveryManTransactionLedgerObserver $deliveryManTransactionLedgerObserver,
        private readonly WalletTransactionLedgerObserver $walletTransactionLedgerObserver,
        private readonly LoyaltyPointTransactionLedgerObserver $loyaltyPointTransactionLedgerObserver,
    ) {}

    public function handle(LedgerBackfillBatchRequestedEvent $event): void
    {
        $handler = $this->domain(domain: $event->domain, origin: $event->origin);

        if ($handler === null) {
            return;
        }

        [$source, $record] = $handler;
        $rows = $source->getForLedgerBackfill(afterId: $event->afterId, limit: $event->limit);
        $entries = [];

        foreach ($rows as $row) {
            array_push($entries, ...array_map(static fn (array $entry): array => $entry + ['source_id' => (int) $row->id], $record($row)));
        }

        $event->respond(
            lastId: (int) ($rows->last()?->id ?? $event->afterId),
            processed: $rows->count(),
            entries: $entries,
        );
    }

    private function shopIds(): array
    {
        return $this->shopIds ??= $this->shopService->getShopIdsByOwner();
    }

    private function domain(string $domain, string $origin): ?array
    {
        return match ($domain) {
            'orders' => [$this->orderService, fn (Model $order): array => $this->orderLedgerObserver->recordOrder(order: $order, shopIds: $this->shopIds(), origin: $origin)],
            'refunds' => [$this->refundRequestService, fn (Model $refund): array => $this->refundRequestLedgerObserver->recordRefundStatus(refund: $refund, origin: $origin)],
            'payouts' => [$this->withdrawRequestService, fn (Model $request): array => $this->withdrawRequestLedgerObserver->recordPayout(request: $request, origin: $origin)],
            'cash' => [$this->deliveryManTransactionService, fn (Model $row): array => $this->deliveryManTransactionLedgerObserver->recordCashCollection(row: $row, origin: $origin)],
            'wallet' => [$this->walletTransactionService, fn (Model $row): array => $this->walletTransactionLedgerObserver->recordWalletTransaction(row: $row, origin: $origin)],
            'loyalty' => [$this->loyaltyPointTransactionService, fn (Model $row): array => $this->loyaltyPointTransactionLedgerObserver->recordLoyaltyPointTransaction(row: $row, origin: $origin)],
            default => null,
        };
    }
}

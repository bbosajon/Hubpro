<?php

namespace App\Builder;

use App\Models\WalletTransaction;
use App\Services\New\CustomerService;
use App\Services\New\OrderService;
use App\Services\New\WalletTransactionService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Builder\app\Contracts\WalletProvider as WalletProviderContract;
use Modules\Builder\app\ValueObjects\PaginatedResult;
use Modules\Builder\app\ValueObjects\Storefront\WalletSummaryDTO;

class WalletProvider implements WalletProviderContract
{
    private const TYPE_LABELS = [
        'add_fund' => 'Add Fund',
        'add_fund_by_admin' => 'Admin Bonus',
        'order_place' => 'Order Place',
        'order_refund' => 'Order Refund',
        'loyalty_point' => 'Loyalty Point',
        'due_payment_for_order' => 'Due Payment',
        'referral_earning' => 'Referral',
        'auction_entry_fee' => 'Auction Entry Fee',
        'auction_claim_payment' => 'Auction Claim Payment',
        'auction_commission_payment' => 'Auction Commission Payment',
        'auction_refund' => 'Auction Refund',
    ];

    public function __construct(
        private readonly CustomerService $customerService,
        private readonly OrderService $orderService,
        private readonly WalletTransactionService $walletTransactionService,
    ) {}

    public function summary(int $customerId): WalletSummaryDTO
    {
        if ($customerId <= 0) {
            return $this->emptySummary();
        }

        $user = $this->customerService->find(id: $customerId);
        if (! $user) {
            return $this->emptySummary();
        }

        $totalOrders = $this->orderService->count(filters: ['customer_id' => $customerId, 'is_guest' => 0]);

        $joinedDaysAgo = $user->created_at
            ? max(0, (int) Carbon::parse($user->created_at)->diffInDays(now()))
            : 0;

        return WalletSummaryDTO::fromArray([
            'balance' => $this->money($user->wallet_balance),
            'loyaltyPoint' => (float) $user->loyalty_point,
            'joinedDaysAgo' => $joinedDaysAgo,
            'totalOrders' => $totalOrders,
            'transactionTypes' => $this->distinctTransactionTypes($customerId),
        ]);
    }

    public function transactions(int $customerId, ?string $type, int $perPage, int $page): PaginatedResult
    {
        if ($customerId <= 0) {
            return PaginatedResult::fromPaginator(new LengthAwarePaginator([], 0, $perPage, $page, ['pageName' => 'walletPage']));
        }

        $filters = ['user_id' => $customerId];

        $filterSlug = $this->normaliseType($type);
        if ($filterSlug !== null) {
            $filters['transaction_type'] = $filterSlug;
        }

        $paginator = $this->walletTransactionService
            ->getList(dataLimit: $perPage, page: $page, filters: $filters, sortBy: WalletTransactionService::SORT_NEWEST_ID)
            ->through(fn (WalletTransaction $txn) => $this->mapTransaction($txn));

        return PaginatedResult::fromPaginator($paginator);
    }

    public function initiateAddFund(int $customerId, float $amount, string $methodKey, string $paymentPlatform = 'web'): array
    {
        return [
            'success' => false,
            'walletPaymentId' => null,
            'paymentRedirect' => null,
            'errors' => [['code' => 'unavailable', 'message' => translate('Wallet top up is currently unavailable') ?: 'Wallet top-up is currently unavailable.']],
        ];
    }

    public function addFundResult(int $walletPaymentId): ?array
    {
        return null;
    }

    private function emptySummary(): WalletSummaryDTO
    {
        return WalletSummaryDTO::fromArray([
            'balance' => 0.0,
            'loyaltyPoint' => 0.0,
            'joinedDaysAgo' => 0,
            'totalOrders' => 0,
            'transactionTypes' => [],
        ]);
    }

    private function distinctTransactionTypes(int $customerId): array
    {
        $slugs = $this->walletTransactionService->getUsedTransactionTypes(customerId: $customerId);

        $rows = [];
        foreach ($slugs as $slug) {
            $rows[] = ['slug' => (string) $slug, 'label' => $this->labelFor((string) $slug)];
        }
        usort($rows, fn ($a, $b) => strcmp($a['label'], $b['label']));

        return $rows;
    }

    private function mapTransaction(WalletTransaction $txn): array
    {
        $credit = $this->money($txn->credit);
        $debit = $this->money($txn->debit);
        $direction = (float) $txn->credit >= (float) $txn->debit ? 'credit' : 'debit';
        $slug = (string) ($txn->transaction_type ?? '');

        return [
            'id' => (int) $txn->id,
            'transactionId' => (string) $txn->transaction_id,
            'type' => $slug,
            'typeLabel' => $this->labelFor($slug),
            'credit' => $credit,
            'debit' => $debit,
            'amount' => $direction === 'credit' ? $credit : $debit,
            'direction' => $direction,
            'balance' => $this->money($txn->balance),
            'reference' => $txn->reference !== null ? (string) $txn->reference : null,
            'date' => $txn->created_at ? Carbon::parse($txn->created_at)->format('d M Y, h:iA') : '',
        ];
    }

    private function money(float|int|null $amount): float
    {
        return (float) webCurrencyConverterOnlyDigit(amount: (float) ($amount ?? 0));
    }

    private function normaliseType(?string $type): ?string
    {
        if ($type === null) {
            return null;
        }
        $trimmed = trim($type);
        if ($trimmed === '' || strtolower($trimmed) === 'all') {
            return null;
        }

        return $trimmed;
    }

    private function labelFor(string $slug): string
    {
        return self::TYPE_LABELS[$slug] ?? ucwords(str_replace('_', ' ', $slug));
    }
}

<?php

namespace Tests\Feature\Wallet;

use App\Models\WalletTransaction;
use App\Services\New\WalletTransactionService;
use Illuminate\Support\Collection;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CustomerWalletLedgerReadTest extends TestCase
{
    use InteractsWithApiTestEnvironment;

    private const CUSTOMER_SAMPLE = 5;

    private const PAGE_SIZE = 3;

    private const COMPARED_FIELDS = ['id', 'user_id', 'transaction_id', 'reference', 'transaction_type', 'business_module', 'credit', 'debit', 'admin_bonus', 'balance', 'payment_method', 'created_at'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_customer_wallet_rows_read_from_the_ledger_equal_the_wallet_view(): void
    {
        $customerIds = $this->requireFixture($this->customerIdsWithWalletRows(), 'customer wallet transactions');
        $service = app(WalletTransactionService::class);

        foreach ($customerIds as $customerId) {
            $this->assertSame(
                $this->comparable(rows: WalletTransaction::query()->where('user_id', $customerId)->get()),
                $this->comparable(rows: $service->getList(dataLimit: 'all', filters: ['user_id' => $customerId])),
                "customer {$customerId}",
            );
        }
    }

    public function test_a_wallet_page_carries_the_view_running_balance_and_total(): void
    {
        $customerId = $this->requireFixture(($this->customerIdsWithWalletRows() ?? [])[0] ?? null, 'customer wallet transactions');
        $service = app(WalletTransactionService::class);

        $page = $service->getList(dataLimit: self::PAGE_SIZE, page: 1, filters: ['user_id' => $customerId]);
        $viewRows = WalletTransaction::query()->where('user_id', $customerId)->latest()->get();

        $this->assertSame($viewRows->count(), $page->total());
        $this->assertSame(
            $viewRows->whereIn('id', $page->getCollection()->modelKeys())->pluck('balance', 'id')->map(fn (mixed $balance): float => round((float) $balance, 6))->sortKeys()->all(),
            $page->getCollection()->pluck('balance', 'id')->map(fn (mixed $balance): float => round((float) $balance, 6))->sortKeys()->all(),
        );
    }

    public function test_used_transaction_types_match_the_wallet_view(): void
    {
        $customerId = $this->requireFixture(($this->customerIdsWithWalletRows() ?? [])[0] ?? null, 'customer wallet transactions');

        $this->assertEqualsCanonicalizing(
            WalletTransaction::query()->where('user_id', $customerId)->whereNotNull('transaction_type')->distinct()->pluck('transaction_type')->all(),
            app(WalletTransactionService::class)->getUsedTransactionTypes(customerId: $customerId),
        );
    }

    public function test_all_customer_wallet_rows_summary_and_page_equal_the_wallet_view(): void
    {
        $this->requireFixture($this->customerIdsWithWalletRows(), 'customer wallet transactions');
        $service = app(WalletTransactionService::class);
        $viewRows = WalletTransaction::query()->latest()->get();
        $page = $service->getList(dataLimit: self::PAGE_SIZE, page: 1);

        $this->assertSame($this->comparable(rows: $viewRows), $this->comparable(rows: $service->getList(dataLimit: 'all')));
        $this->assertSame($viewRows->count(), $page->total());
        $this->assertEqualsWithDelta((float) $viewRows->sum(fn (WalletTransaction $row): float => $row->credit + $row->admin_bonus), $service->getTransactionSummary()['credit'], 0.0001);
        $this->assertEqualsWithDelta((float) $viewRows->sum('debit'), $service->getTransactionSummary()['debit'], 0.0001);
        $this->assertSame(
            $viewRows->whereIn('id', $page->getCollection()->modelKeys())->pluck('balance', 'id')->map(fn (mixed $balance): float => round((float) $balance, 6))->sortKeys()->all(),
            $page->getCollection()->pluck('balance', 'id')->map(fn (mixed $balance): float => round((float) $balance, 6))->sortKeys()->all(),
        );
    }

    /** @return array<int, int>|null */
    private function customerIdsWithWalletRows(): ?array
    {
        return WalletTransaction::query()
            ->selectRaw('user_id, COUNT(*) AS transaction_count')
            ->groupBy('user_id')
            ->orderByDesc('transaction_count')
            ->limit(self::CUSTOMER_SAMPLE)
            ->pluck('user_id')
            ->map(fn (mixed $customerId): int => (int) $customerId)
            ->all() ?: null;
    }

    /** @return array<int, array<string, string>> */
    private function comparable(Collection $rows): array
    {
        return $rows
            ->map(fn (WalletTransaction $row): array => collect(self::COMPARED_FIELDS)
                ->mapWithKeys(fn (string $field): array => [$field => is_float($row->{$field}) ? (string) round($row->{$field}, 6) : (string) $row->{$field}])
                ->all())
            ->sortBy('id')
            ->values()
            ->all();
    }
}

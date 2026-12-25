<?php

namespace App\Console\Commands;

use App\Observers\Ledger\OrderLedgerObserver;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\OrderService;
use App\Services\New\ShopService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class RedateLegacyOrderDeliveries extends Command
{
    protected $signature = 'ledger:redate-legacy-deliveries {--apply : Re-date the journals; without it the command only lists what it would change} {--chunk=200 : Orders per batch}';

    protected $description = 'Re-date delivered orders that have no delivered history to their settlement date, else their order date';

    private const RESULT_WOULD_REDATE = 'would_redate';

    private array $results = [];

    private array $rows = [];

    public function handle(OrderService $orderService, ShopService $shopService, OrderLedgerObserver $orderLedgerObserver): int
    {
        $isApplying = (bool) $this->option('apply');
        $shopIds = $shopService->getShopIdsByOwner();

        $orderService->chunkDeliveredOrdersWithoutDeliveryHistoryForLedger(
            callback: fn (Collection $orders) => $orders->each(fn (Model $order) => $this->redateOrder(order: $order, shopIds: $shopIds, observer: $orderLedgerObserver, isApplying: $isApplying)),
            chunkSize: max((int) $this->option('chunk'), 1),
        );

        $this->table(['Order', 'New delivery date', 'Result'], $this->rows);
        $this->table(['Result', 'Orders'], collect($this->results)->map(fn (int $count, string $result): array => [$result, $count])->values()->all());

        if (! $isApplying) {
            $this->warn('Dry run: nothing was changed. Run again with --apply to re-date these deliveries.');

            return self::SUCCESS;
        }

        Log::info('ledger:redate-legacy-deliveries re-dated order deliveries', ['results' => $this->results, 'orders' => array_column($this->rows, 0)]);

        return ($this->results[LedgerPostingService::RESULT_NOT_POSTED] ?? 0) + ($this->results[OrderLedgerObserver::RESULT_REFUSED] ?? 0) + ($this->results[OrderLedgerObserver::RESULT_FAILED] ?? 0) > 0
            ? self::FAILURE
            : self::SUCCESS;
    }

    private function redateOrder(Model $order, array $shopIds, OrderLedgerObserver $observer, bool $isApplying): void
    {
        $deliveredAt = $observer->getDeliveryRedateDate(order: $order, shopIds: $shopIds);

        if ($deliveredAt === null) {
            $this->countResult(result: LedgerPostingService::RESULT_NOTHING_TO_POST);

            return;
        }

        $result = $isApplying
            ? ($observer->recordDeliveryRedate(order: $order, shopIds: $shopIds)[0]['result'] ?? OrderLedgerObserver::RESULT_FAILED)
            : self::RESULT_WOULD_REDATE;

        $this->countResult(result: $result);
        $this->rows[] = [$order->id, $deliveredAt, $result];
    }

    private function countResult(string $result): void
    {
        $this->results[$result] = ($this->results[$result] ?? 0) + 1;
    }
}

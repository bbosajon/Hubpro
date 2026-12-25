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

class CorrectPosOrderLedger extends Command
{
    protected $signature = 'ledger:correct-pos-orders {--apply : Post the correction journals; without it the command only lists what it would post} {--chunk=200 : Orders per batch}';

    protected $description = 'Re-book delivered POS orders on their invoice total, with the coupon on a vendor POS sale charged to the vendor';

    private const RESULT_WOULD_POST = 'would_post';

    private array $results = [];

    private array $rows = [];

    public function handle(OrderService $orderService, ShopService $shopService, OrderLedgerObserver $orderLedgerObserver): int
    {
        $isApplying = (bool) $this->option('apply');
        $shopIds = $shopService->getShopIdsByOwner();

        $orderService->chunkPosOrdersForLedger(
            callback: fn (Collection $orders) => $orders->each(fn (Model $order) => $this->correctOrder(order: $order, shopIds: $shopIds, observer: $orderLedgerObserver, isApplying: $isApplying)),
            chunkSize: max((int) $this->option('chunk'), 1),
        );

        $this->table(['Order', 'Owner', 'Collected change', 'Result'], $this->rows);
        $this->table(['Result', 'Orders'], collect($this->results)->map(fn (int $count, string $result): array => [$result, $count])->values()->all());

        if (! $isApplying) {
            $this->warn('Dry run: nothing was posted. Run again with --apply to post these corrections.');

            return self::SUCCESS;
        }

        Log::info('ledger:correct-pos-orders posted POS order corrections', ['results' => $this->results, 'orders' => array_column($this->rows, 0)]);

        return ($this->results[LedgerPostingService::RESULT_NOT_POSTED] ?? 0) + ($this->results[OrderLedgerObserver::RESULT_REFUSED] ?? 0) + ($this->results[OrderLedgerObserver::RESULT_FAILED] ?? 0) > 0
            ? self::FAILURE
            : self::SUCCESS;
    }

    private function correctOrder(Model $order, array $shopIds, OrderLedgerObserver $observer, bool $isApplying): void
    {
        $lines = $observer->getDeliveryCorrectionLines(order: $order, shopIds: $shopIds);

        if ($lines === []) {
            $this->countResult(result: LedgerPostingService::RESULT_NOTHING_TO_POST);

            return;
        }

        $result = $isApplying
            ? ($observer->recordDeliveryCorrection(order: $order, shopIds: $shopIds, origin: LedgerPostingService::ORIGIN_BACKFILL)[0]['result'] ?? OrderLedgerObserver::RESULT_FAILED)
            : self::RESULT_WOULD_POST;

        $this->countResult(result: $result);
        $this->rows[] = [$order->id, $order->seller_is, $this->collectedChange(lines: $lines), $result];
    }

    private function collectedChange(array $lines): string
    {
        $collectorLine = $lines[0];

        return ($collectorLine['side'] === 'debit' ? '+' : '−').$collectorLine['amount'];
    }

    private function countResult(string $result): void
    {
        $this->results[$result] = ($this->results[$result] ?? 0) + 1;
    }
}

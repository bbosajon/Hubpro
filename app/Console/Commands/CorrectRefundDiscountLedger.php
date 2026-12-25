<?php

namespace App\Console\Commands;

use App\Observers\Ledger\RefundRequestLedgerObserver;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\RefundRequestService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class CorrectRefundDiscountLedger extends Command
{
    protected $signature = 'ledger:correct-refund-discounts {--apply : Post the correction journals; without it the command only lists what it would post} {--chunk=200 : Refunds per batch}';

    protected $description = 'Reverse the coupon and referral share that older in-house refund journals left in In-house sales and the platform discount accounts';

    private const RESULT_WOULD_POST = 'would_post';

    private array $results = [];

    private array $rows = [];

    public function handle(RefundRequestService $refundRequestService, RefundRequestLedgerObserver $refundRequestLedgerObserver): int
    {
        $isApplying = (bool) $this->option('apply');

        $refundRequestService->chunkForLedgerBackfill(
            callback: fn (Collection $refunds) => $refunds->each(fn (Model $refund) => $this->correctRefund(refund: $refund, observer: $refundRequestLedgerObserver, isApplying: $isApplying)),
            chunkSize: max((int) $this->option('chunk'), 1),
            statuses: [RefundRequestService::STATUS_APPROVED, RefundRequestService::STATUS_REFUNDED],
        );

        $this->table(['Refund', 'Order', 'Amount reversed', 'Result'], $this->rows);
        $this->table(['Result', 'Refunds'], collect($this->results)->map(fn (int $count, string $result): array => [$result, $count])->values()->all());

        if (! $isApplying) {
            $this->warn('Dry run: nothing was posted. Run again with --apply to post these corrections.');

            return self::SUCCESS;
        }

        Log::info('ledger:correct-refund-discounts posted refund discount corrections', ['results' => $this->results, 'refunds' => array_column($this->rows, 0)]);

        return ($this->results[LedgerPostingService::RESULT_NOT_POSTED] ?? 0) + ($this->results[RefundRequestLedgerObserver::RESULT_REFUSED] ?? 0) + ($this->results[RefundRequestLedgerObserver::RESULT_FAILED] ?? 0) > 0
            ? self::FAILURE
            : self::SUCCESS;
    }

    private function correctRefund(Model $refund, RefundRequestLedgerObserver $observer, bool $isApplying): void
    {
        $lines = $observer->getRefundDiscountCorrectionLines(refund: $refund);

        if ($lines === []) {
            $this->countResult(result: LedgerPostingService::RESULT_NOTHING_TO_POST);

            return;
        }

        $result = $isApplying
            ? ($observer->recordRefundDiscountCorrection(refund: $refund, origin: LedgerPostingService::ORIGIN_BACKFILL)[0]['result'] ?? RefundRequestLedgerObserver::RESULT_FAILED)
            : self::RESULT_WOULD_POST;

        $this->countResult(result: $result);
        $this->rows[] = [$refund->id, $refund->order_id, $lines[0]['amount'], $result];
    }

    private function countResult(string $result): void
    {
        $this->results[$result] = ($this->results[$result] ?? 0) + 1;
    }
}

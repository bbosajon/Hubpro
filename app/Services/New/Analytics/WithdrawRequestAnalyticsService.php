<?php

namespace App\Services\New\Analytics;

use App\Services\New\WithdrawRequestService;
use App\Traits\ComparablePeriodTrait;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class WithdrawRequestAnalyticsService extends WithdrawRequestService
{
    use ComparablePeriodTrait;

    private const PENDING = 0;

    public const RECIPIENT_VENDOR = 'vendor';

    public const RECIPIENT_DELIVERY_MAN = 'delivery_man';

    private const AMOUNT = 'CAST(amount AS DECIMAL(30, 12))';

    private const RECIPIENT = "CASE WHEN delivery_man_id IS NULL THEN 'vendor' ELSE 'delivery_man' END";

    public function getPeriodTotals(CarbonInterface $from, CarbonInterface $to, ?string $recipient = null, ?int $sellerId = null): array
    {
        return $this->periodQuery(from: $from, to: $to, recipient: $recipient, sellerId: $sellerId)
            ->selectRaw(self::RECIPIENT.' AS recipient, approved, COUNT(*) AS requests, SUM('.self::AMOUNT.') AS amount')
            ->groupBy('recipient', 'approved')
            ->toBase()
            ->get()
            ->map(fn (object $row): array => ['recipient' => $row->recipient, 'status' => (int) $row->approved, 'requests' => (int) $row->requests, 'amount' => (float) $row->amount])
            ->all();
    }

    public function getAmountTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $recipient = null, ?int $sellerId = null): array
    {
        $bucket = $this->intervalBucketExpression(interval: $interval, column: 'created_at');

        return $this->periodQuery(from: $from, to: $to, recipient: $recipient, sellerId: $sellerId)
            ->selectRaw("{$bucket} AS bucket, approved, SUM(".self::AMOUNT.') AS amount')
            ->groupBy('bucket', 'approved')
            ->toBase()
            ->get()
            ->groupBy('bucket')
            ->map(fn ($rows): array => $rows->mapWithKeys(fn (object $row): array => [(int) $row->approved => (float) $row->amount])->all())
            ->all();
    }

    public function getPeriodList(CarbonInterface $from, CarbonInterface $to, ?string $recipient, ?string $searchValue, int|string $dataLimit = DEFAULT_DATA_LIMIT, ?int $page = null, ?int $sellerId = null, ?int $approved = null, bool $isRecipientNameSearchable = false): LengthAwarePaginator
    {
        return $this->periodQuery(from: $from, to: $to, recipient: $recipient, sellerId: $sellerId)
            ->with(['seller:id,f_name,l_name', 'deliveryMan:id,f_name,l_name'])
            ->when($approved !== null, fn (Builder $query) => $query->where('approved', $approved))
            ->when($searchValue !== null && $searchValue !== '', fn (Builder $query) => $isRecipientNameSearchable
                ? $this->whereRequestNumberOrRecipientName(query: $query, searchValue: $searchValue)
                : $this->whereRequestNumber(query: $query, searchValue: $searchValue))
            ->latest('id')
            ->paginate(perPage: (int) $dataLimit, page: $page);
    }

    public function countPendingRequests(?string $recipient = null, ?int $sellerId = null, ?string $deliveryManOwnerIs = null): int
    {
        return $this->model->newQuery()
            ->where('approved', self::PENDING)
            ->when($recipient === self::RECIPIENT_VENDOR, fn (Builder $query) => $query->whereNull('delivery_man_id'))
            ->when($recipient === self::RECIPIENT_DELIVERY_MAN, fn (Builder $query) => $query->whereNotNull('delivery_man_id'))
            ->when($sellerId !== null, fn (Builder $query) => $query->whereNull('delivery_man_id')->where('seller_id', $sellerId))
            ->when($deliveryManOwnerIs !== null, fn (Builder $query) => $query->whereHas('deliveryMan', fn (Builder $deliveryMan) => $deliveryMan->ownedBy($deliveryManOwnerIs)))
            ->count();
    }

    private function whereRequestNumber(Builder $query, string $searchValue): Builder
    {
        $number = $this->requestNumber(searchValue: $searchValue);

        return ctype_digit($number) ? $query->whereRaw('CAST('.$query->getModel()->getQualifiedKeyName().' AS CHAR) LIKE ?', ['%'.$number.'%']) : $query->whereRaw('1 = 0');
    }

    private function whereRequestNumberOrRecipientName(Builder $query, string $searchValue): Builder
    {
        $number = $this->requestNumber(searchValue: $searchValue);
        $namePattern = '%'.$this->escapeLikeWildcards(trim($searchValue)).'%';
        $recipientIdsByName = fn (string $relation): Builder => $query->getModel()->{$relation}()->getRelated()->newQuery()
            ->select('id')
            ->whereRaw("CONCAT_WS(' ', f_name, l_name) LIKE ?", [$namePattern]);

        return $query->where(fn (Builder $search) => $search
            ->when(ctype_digit($number), fn (Builder $byNumber) => $byNumber->orWhereRaw('CAST('.$query->getModel()->getQualifiedKeyName().' AS CHAR) LIKE ?', ['%'.$number.'%']))
            ->orWhereIn('seller_id', $recipientIdsByName('seller'))
            ->orWhereIn('delivery_man_id', $recipientIdsByName('deliveryMan')));
    }

    private function requestNumber(string $searchValue): string
    {
        return ltrim((string) preg_replace('/^#?('.preg_quote(self::DISPLAY_ID_PREFIX, '/').'|'.preg_quote(self::ADMIN_DISPLAY_ID_PREFIX, '/').')?/i', '', trim($searchValue)), '0');
    }

    private function periodQuery(CarbonInterface $from, CarbonInterface $to, ?string $recipient, ?int $sellerId = null): Builder
    {
        return $this->model->newQuery()
            ->whereBetween('created_at', [$from, $to])
            ->when($recipient === self::RECIPIENT_VENDOR, fn (Builder $query) => $query->whereNull('delivery_man_id'))
            ->when($recipient === self::RECIPIENT_DELIVERY_MAN, fn (Builder $query) => $query->whereNotNull('delivery_man_id'))
            ->when($sellerId !== null, fn (Builder $query) => $query->whereNull('delivery_man_id')->where('seller_id', $sellerId));
    }

    public function getLifetimeStatusTotals(?string $recipient = null, ?int $sellerId = null): array
    {
        return $this->recipientQuery(recipient: $recipient, sellerId: $sellerId)
            ->selectRaw('approved, COUNT(*) AS requests, COALESCE(SUM('.self::AMOUNT.'), 0) AS amount')
            ->groupBy('approved')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [(int) $row->approved => ['requests' => (int) $row->requests, 'amount' => (float) $row->amount]])
            ->all();
    }

    public function getDecisionTotalsBetween(CarbonInterface $from, CarbonInterface $to, ?string $recipient = null, ?int $sellerId = null): array
    {
        return $this->decisionQuery(from: $from, to: $to, recipient: $recipient, sellerId: $sellerId)
            ->selectRaw('approved, COUNT(*) AS requests, COALESCE(SUM('.self::AMOUNT.'), 0) AS amount')
            ->groupBy('approved')
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [(int) $row->approved => ['requests' => (int) $row->requests, 'amount' => (float) $row->amount]])
            ->all();
    }

    public function getDecisionTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $recipient = null, ?int $sellerId = null): array
    {
        $bucket = $this->intervalBucketExpression(interval: $interval, column: 'updated_at');

        return $this->decisionQuery(from: $from, to: $to, recipient: $recipient, sellerId: $sellerId)
            ->selectRaw("{$bucket} AS bucket, approved, SUM(".self::AMOUNT.') AS amount')
            ->groupBy('bucket', 'approved')
            ->toBase()
            ->get()
            ->groupBy('bucket')
            ->map(fn ($rows): array => $rows->mapWithKeys(fn (object $row): array => [(int) $row->approved => (float) $row->amount])->all())
            ->all();
    }

    public function getMethodSummary(CarbonInterface $from, CarbonInterface $to, ?string $recipient = null, ?int $sellerId = null): array
    {
        return $this->periodQuery(from: $from, to: $to, recipient: $recipient, sellerId: $sellerId)
            ->selectRaw('withdrawal_method_id, COUNT(*) AS requests, COALESCE(SUM('.self::AMOUNT.'), 0) AS amount')
            ->selectRaw('SUM(CASE WHEN approved = ? THEN 1 ELSE 0 END) AS approved_requests', [self::APPROVAL_APPROVED])
            ->selectRaw('SUM(CASE WHEN approved = ? THEN 1 ELSE 0 END) AS denied_requests', [self::APPROVAL_DENIED])
            ->selectRaw('AVG(CASE WHEN approved IN (?, ?) THEN TIMESTAMPDIFF(SECOND, created_at, updated_at) END) AS average_decision_seconds', [self::APPROVAL_APPROVED, self::APPROVAL_DENIED])
            ->groupBy('withdrawal_method_id')
            ->orderByDesc('amount')
            ->toBase()
            ->get()
            ->map(fn (object $row): array => [
                'method_id' => $row->withdrawal_method_id === null ? null : (int) $row->withdrawal_method_id,
                'requests' => (int) $row->requests,
                'amount' => (float) $row->amount,
                'approved' => (int) $row->approved_requests,
                'denied' => (int) $row->denied_requests,
                'average_decision_seconds' => $row->average_decision_seconds === null ? null : (float) $row->average_decision_seconds,
            ])
            ->all();
    }

    private function recipientQuery(?string $recipient, ?int $sellerId): Builder
    {
        return $this->model->newQuery()
            ->when($recipient === self::RECIPIENT_VENDOR, fn (Builder $query) => $query->whereNull('delivery_man_id'))
            ->when($recipient === self::RECIPIENT_DELIVERY_MAN, fn (Builder $query) => $query->whereNotNull('delivery_man_id'))
            ->when($sellerId !== null, fn (Builder $query) => $query->whereNull('delivery_man_id')->where('seller_id', $sellerId));
    }

    private function decisionQuery(CarbonInterface $from, CarbonInterface $to, ?string $recipient, ?int $sellerId): Builder
    {
        return $this->recipientQuery(recipient: $recipient, sellerId: $sellerId)
            ->whereIn('approved', [self::APPROVAL_APPROVED, self::APPROVAL_DENIED])
            ->whereBetween('updated_at', [$from, $to]);
    }
}

<?php

namespace App\Services\New\Analytics\Vendor;

use App\Services\New\Analytics\WithdrawRequestAnalyticsService;
use App\Services\New\VendorWalletService;
use App\Services\New\WithdrawalMethodService;
use App\Services\New\WithdrawRequestService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;

class VendorWithdrawalReportBuilder
{
    public const CARD_BALANCE = 'balance';

    private const APPROVAL_BY_STATUS = [
        WithdrawRequestService::STATUS_PENDING => WithdrawRequestService::APPROVAL_PENDING,
        WithdrawRequestService::STATUS_APPROVED => WithdrawRequestService::APPROVAL_APPROVED,
        WithdrawRequestService::STATUS_DENIED => WithdrawRequestService::APPROVAL_DENIED,
    ];

    public function __construct(
        private readonly WithdrawRequestAnalyticsService $withdrawRequestAnalyticsService,
        private readonly WithdrawalMethodService $withdrawalMethodService,
        private readonly VendorWalletService $vendorWalletService,
    ) {}

    public static function statuses(): array
    {
        return array_keys(self::APPROVAL_BY_STATUS);
    }

    public function walletFigures(int $sellerId, array $period): array
    {
        $wallet = $this->vendorWalletService->findBy(params: ['seller_id' => $sellerId]);
        $lifetime = $this->withdrawRequestAnalyticsService->getLifetimeStatusTotals(recipient: WithdrawRequestAnalyticsService::RECIPIENT_VENDOR, sellerId: $sellerId);
        $decided = $this->withdrawRequestAnalyticsService->getDecisionTotalsBetween(from: $period['start'], to: $period['end'], recipient: WithdrawRequestAnalyticsService::RECIPIENT_VENDOR, sellerId: $sellerId);
        $pending = $lifetime[WithdrawRequestService::APPROVAL_PENDING] ?? ['requests' => 0, 'amount' => 0.0];
        $approved = $lifetime[WithdrawRequestService::APPROVAL_APPROVED] ?? ['requests' => 0, 'amount' => 0.0];
        $denied = $decided[WithdrawRequestService::APPROVAL_DENIED] ?? ['requests' => 0, 'amount' => 0.0];

        return [
            'pending' => $pending,
            'approved' => $approved,
            'denied' => $denied,
            'withdrawn' => (float) ($wallet?->withdrawn ?? 0),
            'balance' => (float) ($wallet?->total_earning ?? 0),
        ];
    }

    public function walletCards(array $figures): array
    {
        ['pending' => $pending, 'approved' => $approved, 'denied' => $denied, 'withdrawn' => $withdrawn, 'balance' => $balance] = $figures;
        $requestedAmount = (float) $pending['amount'] + $withdrawn + (float) $denied['amount'];
        $share = fn (float $amount): float => $requestedAmount > 0 ? round(min(100, $amount / $requestedAmount * 100), 1) : 0.0;

        return [
            ['key' => self::CARD_BALANCE, 'label' => translate('Withdrawable balance'), 'tone' => 'good', 'amount' => $balance, 'badge' => null, 'note' => translate('Current wallet balance'), 'share' => null],
            ['key' => 'pending', 'label' => translate('Pending'), 'tone' => 'amber', 'amount' => $pending['amount'], 'badge' => $this->requestCount(count: $pending['requests']), 'note' => translate('Waiting for admin'), 'share' => $share((float) $pending['amount'])],
            ['key' => 'withdrawn', 'label' => translate('Total withdrawn'), 'tone' => 'good', 'amount' => $withdrawn, 'badge' => $this->requestCount(count: $approved['requests']), 'note' => translate('All time'), 'share' => $share($withdrawn)],
            ['key' => 'denied', 'label' => translate('Denied'), 'tone' => 'bad', 'amount' => $denied['amount'], 'badge' => $this->requestCount(count: $denied['requests']), 'note' => translate('This period'), 'share' => $share((float) $denied['amount'])],
        ];
    }

    private function requestCount(int $count): string
    {
        return isSingularCount(number_format($count)) ? translate(':count request', ['count' => number_format($count)]) : translate(':count requests', ['count' => number_format($count)]);
    }

    public function requestList(int $sellerId, array $period, ?string $searchValue, int $dataLimit, ?int $page = null, ?string $status = null): LengthAwarePaginator
    {
        return $this->withdrawRequestAnalyticsService->getPeriodList(
            from: $period['start'],
            to: $period['end'],
            recipient: WithdrawRequestAnalyticsService::RECIPIENT_VENDOR,
            searchValue: $searchValue,
            dataLimit: $dataLimit,
            page: $page,
            sellerId: $sellerId,
            approved: self::APPROVAL_BY_STATUS[$status] ?? null,
        );
    }

    public function statusCounts(int $sellerId, array $period): array
    {
        $totals = $this->withdrawRequestAnalyticsService->getPeriodTotals(from: $period['start'], to: $period['end'], recipient: WithdrawRequestAnalyticsService::RECIPIENT_VENDOR, sellerId: $sellerId);
        $requestsByApproval = array_column($totals, 'requests', 'status');
        $counts = ['all' => array_sum($requestsByApproval)];

        foreach (self::APPROVAL_BY_STATUS as $status => $approval) {
            $counts[$status] = $requestsByApproval[$approval] ?? 0;
        }

        return $counts;
    }

    public function methodNames(array $methodIds): array
    {
        $methodIds = array_values(array_unique(array_filter($methodIds)));

        if ($methodIds === []) {
            return [];
        }

        return $this->withdrawalMethodService->getList(dataLimit: 'all', filters: ['id' => $methodIds])->pluck('method_name', 'id')->all();
    }

    public function listRows(array $requests): array
    {
        return $this->requestRows(requests: $requests, methodNames: $this->methodNames(methodIds: array_map(fn (Model $withdrawRequest): mixed => $withdrawRequest->withdrawal_method_id, $requests)));
    }

    public function requestRows(array $requests, array $methodNames): array
    {
        $statusLabels = [
            WithdrawRequestService::APPROVAL_PENDING => [WithdrawRequestService::STATUS_PENDING, translate('Pending')],
            WithdrawRequestService::APPROVAL_APPROVED => [WithdrawRequestService::STATUS_APPROVED, translate('Approved')],
            WithdrawRequestService::APPROVAL_DENIED => [WithdrawRequestService::STATUS_DENIED, translate('Denied')],
        ];

        return array_map(function (Model $withdrawRequest) use ($methodNames, $statusLabels): array {
            [$status, $statusLabel] = $statusLabels[(int) $withdrawRequest->approved] ?? $statusLabels[WithdrawRequestService::APPROVAL_PENDING];

            return [
                'id' => (int) $withdrawRequest->id,
                'display_id' => WithdrawRequestService::DISPLAY_ID_PREFIX.$withdrawRequest->id,
                'requested_at' => $withdrawRequest->created_at?->toIso8601String(),
                'requested_on' => $withdrawRequest->created_at?->format('d M Y'),
                'month' => $withdrawRequest->created_at?->format('F Y'),
                'method' => $methodNames[$withdrawRequest->withdrawal_method_id] ?? null,
                'amount' => (float) $withdrawRequest->amount,
                'updated_on' => (int) $withdrawRequest->approved === WithdrawRequestService::APPROVAL_PENDING ? null : $withdrawRequest->updated_at?->format('d M Y'),
                'note' => $withdrawRequest->transaction_note ?: null,
                'status' => $status,
                'status_label' => $statusLabel,
                'withdrawal_method_fields' => $this->decodedMethodFields(fields: $withdrawRequest->withdrawal_method_fields),
            ];
        }, $requests);
    }

    private function decodedMethodFields(mixed $fields): array
    {
        $decodedFields = is_string($fields) ? json_decode($fields, true) : $fields;

        return is_array($decodedFields) ? $decodedFields : [];
    }
}

<?php

namespace App\Http\Resources\V6\Vendor;

use App\Services\New\Analytics\Vendor\VendorWithdrawalReportBuilder;
use Illuminate\Http\Request;

class EarningsReportResource extends AnalyticsReportResource
{
    public function toArray(Request $request): array
    {
        $walletCards = $this->resource['walletCards'];

        return [
            'period' => $this->periodBlock(period: $this->resource['period']),
            'withdrawable_balance' => array_column($walletCards, 'amount', 'key')[VendorWithdrawalReportBuilder::CARD_BALANCE],
            'kpis' => $this->kpis(summaryCards: $this->resource['summaryCards'], walletCards: $walletCards),
            'calculation' => $this->calculation(calculation: $this->resource['calculation']),
            'settlement' => $this->settlement(settlement: $this->resource['settlement']),
            'recent_withdrawals' => $this->resource['recentWithdrawals'],
        ];
    }

    private function kpis(array $summaryCards, array $walletCards): array
    {
        $withdrawalCards = array_filter($walletCards, fn (array $card): bool => $card['key'] !== VendorWithdrawalReportBuilder::CARD_BALANCE);

        return array_map(fn (array $card): array => [
            ...$this->kpi(
                key: $card['key'],
                label: $card['label'],
                value: $card['amount'],
                isMoney: true,
                growth: $card['growth'] ?? null,
                note: $card['note'],
                previous: $card['previous'] ?? null,
            ),
            'badge' => $card['badge'] ?? null,
            'split' => $card['split'] ?? null,
        ], [...$summaryCards, ...array_values($withdrawalCards)]);
    }

    private function settlement(array $settlement): array
    {
        return [
            'total' => $settlement['total'],
            'items' => array_map(fn (string $key, array $item): array => [
                'key' => $key,
                'label' => $item['label'],
                'amount' => $item['amount'],
                'orders' => $item['orders'],
                'share' => $item['share'],
            ], array_keys($settlement['items']), $settlement['items']),
        ];
    }

    private function calculation(array $calculation): array
    {
        $row = fn (array $line): array => [
            'key' => $line['key'],
            'label' => $line['label'],
            'sign' => $line['sign'],
            'amount' => $line['amount'],
            'share' => $line['share'],
        ];
        $summaryRow = fn (array $line): array => array_diff_key($row($line), ['key' => true]);

        return [
            'rows' => array_map($row, $calculation['rows']),
            'before_tax' => $summaryRow($calculation['before_tax']),
            'tax' => $summaryRow($calculation['tax']),
            'total' => $summaryRow($calculation['total']),
            'is_netted' => $calculation['is_netted'],
            'keep_rate' => $calculation['keep_rate'],
        ];
    }
}

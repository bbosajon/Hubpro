<?php

namespace App\Services\New\Analytics;

use App\Services\New\OrderStatusHistoryService;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder as QueryBuilder;

class OrderStatusHistoryAnalyticsService extends OrderStatusHistoryService
{
    public const FIRST_REACHED_AT = 'first_reached_at';

    public function getFirstReachedStatusBetweenQuery(string $status, CarbonInterface $from, CarbonInterface $to): QueryBuilder
    {
        return $this->model->newQuery()
            ->select('order_id')
            ->selectRaw('MIN(created_at) AS '.self::FIRST_REACHED_AT)
            ->where('status', $status)
            ->groupBy('order_id')
            ->havingRaw('MIN(created_at) BETWEEN ? AND ?', [$from, $to])
            ->toBase();
    }

    public function getFirstReachedStatusTimeQuery(string $status, string $orderIdColumn): QueryBuilder
    {
        return $this->model->newQuery()
            ->selectRaw('MIN(created_at)')
            ->where('status', $status)
            ->whereColumn($this->model->qualifyColumn('order_id'), $orderIdColumn)
            ->toBase();
    }

    public function getReachedStatusQuery(string $status, string $orderIdColumn): QueryBuilder
    {
        return $this->model->newQuery()
            ->selectRaw('1')
            ->where('status', $status)
            ->whereNotNull('created_at')
            ->whereColumn($this->model->qualifyColumn('order_id'), $orderIdColumn)
            ->toBase();
    }
}

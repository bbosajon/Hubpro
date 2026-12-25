<?php

namespace Tests\Feature\Order\Concerns;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

trait SimulatesConcurrentCommit
{
    private bool $isConcurrentCommitApplied = false;

    private bool $isConcurrentCommitDisarmed = false;

    private function commitConcurrentlyAfterFirstRead(
        array $tables,
        int $rowId,
        Closure $concurrentCommit,
        bool $isLockingReadIncluded = false,
        ?string $disarmingLockTable = null,
        ?int $disarmingLockRowId = null,
    ): void {
        $this->isConcurrentCommitApplied = false;
        $this->isConcurrentCommitDisarmed = false;

        DB::listen(function (QueryExecuted $query) use ($tables, $rowId, $concurrentCommit, $isLockingReadIncluded, $disarmingLockTable, $disarmingLockRowId): void {
            if ($this->isConcurrentCommitApplied || $this->isConcurrentCommitDisarmed) {
                return;
            }

            if ($disarmingLockTable !== null && $this->isLockingReadOf(query: $query, table: $disarmingLockTable, rowId: $disarmingLockRowId ?? $rowId)) {
                $this->isConcurrentCommitDisarmed = true;

                return;
            }

            if (! $this->isReadOf(query: $query, tables: $tables, rowId: $rowId, isLockingReadIncluded: $isLockingReadIncluded)) {
                return;
            }

            $this->isConcurrentCommitApplied = true;
            $concurrentCommit();
        });
    }

    private function isReadOf(QueryExecuted $query, array $tables, int $rowId, bool $isLockingReadIncluded): bool
    {
        $sql = strtolower($query->sql);

        if (! str_starts_with($sql, 'select') || (! $isLockingReadIncluded && str_contains($sql, 'for update'))) {
            return false;
        }

        $isTableRead = collect($tables)->contains(fn (string $table): bool => str_contains($sql, 'from `'.$table.'`'));

        return $isTableRead && $this->hasBinding(query: $query, rowId: $rowId);
    }

    private function isLockingReadOf(QueryExecuted $query, string $table, int $rowId): bool
    {
        $sql = strtolower($query->sql);

        return str_starts_with($sql, 'select')
            && str_contains($sql, 'for update')
            && str_contains($sql, 'from `'.$table.'`')
            && $this->hasBinding(query: $query, rowId: $rowId);
    }

    private function hasBinding(QueryExecuted $query, int $rowId): bool
    {
        return in_array($rowId, array_map('intval', array_filter($query->bindings, 'is_numeric')), true);
    }
}

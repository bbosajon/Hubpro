<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'advanced_search_records';

    private const SHARED_COLUMN = 'shared_text';

    private const TYPE_COLUMNS = [
        'products' => 'products_text',
        'orders' => 'orders_text',
        'reviews' => 'reviews_text',
        'customers' => 'customers_text',
        'refund_requests' => 'refund_requests_text',
        'auction_entry_fee_payments' => 'auction_entry_fee_payments_text',
        'wallet_transactions' => 'wallet_transactions_text',
    ];

    private const SELLER_MARKER = 'zzs';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        $missingColumns = array_filter(
            [self::SHARED_COLUMN => $this->sharedExpression(), ...array_combine(array_values(self::TYPE_COLUMNS), array_map(fn (string $recordType): string => $this->typeExpression(recordType: $recordType), array_keys(self::TYPE_COLUMNS)))],
            fn (string $column): bool => ! Schema::hasColumn(self::TABLE, $column),
            ARRAY_FILTER_USE_KEY,
        );

        if ($missingColumns !== []) {
            DB::statement('ALTER TABLE `'.DB::getTablePrefix().self::TABLE.'` '.implode(', ', array_map(
                fn (string $column, string $expression): string => "ADD COLUMN `{$column}` TEXT COLLATE utf8mb4_unicode_ci GENERATED ALWAYS AS ({$expression}) STORED NULL",
                array_keys($missingColumns),
                $missingColumns,
            )));
        }

        foreach ([self::SHARED_COLUMN, ...array_values(self::TYPE_COLUMNS)] as $column) {
            if (! Schema::hasIndex(self::TABLE, $this->indexName(column: $column))) {
                Schema::table(self::TABLE, fn (Blueprint $table) => $table->fullText([$column], $this->indexName(column: $column)));
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        foreach ([self::SHARED_COLUMN, ...array_values(self::TYPE_COLUMNS)] as $column) {
            if (Schema::hasIndex(self::TABLE, $this->indexName(column: $column))) {
                Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropFullText($this->indexName(column: $column)));
            }

            if (Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }

    private function sharedExpression(): string
    {
        $recordTypes = implode(', ', array_map(fn (string $recordType): string => "'{$recordType}'", array_keys(self::TYPE_COLUMNS)));

        return "IF(`record_type` NOT IN ({$recordTypes}), `search_text`, NULL)";
    }

    private function typeExpression(string $recordType): string
    {
        return "IF(`record_type` = '{$recordType}', CONCAT(`search_text`, IF(`seller_id` IS NULL, '', CONCAT(' ".self::SELLER_MARKER."', `seller_id`))), NULL)";
    }

    private function indexName(string $column): string
    {
        return self::TABLE.'_'.$column.'_fulltext';
    }
};

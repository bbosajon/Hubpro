<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'ledger_journal_figures';

    private const INDEXES = [
        'ledger_journal_figures_vendor_line_index' => ['is_active', 'has_vendor_line', 'occurred_at', 'segment', 'event', 'origin', 'source_type', 'source_id', 'vendor_line_amount'],
        'ledger_journal_figures_earning_flags_index' => ['is_active', 'occurred_at', 'segment', 'event', 'origin', 'has_revenue_line', 'has_vendor_line'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        foreach (self::INDEXES as $index => $columns) {
            if (Schema::hasIndex(self::TABLE, $index)) {
                continue;
            }

            Schema::table(self::TABLE, function (Blueprint $table) use ($index, $columns) {
                $table->index($columns, $index);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        foreach (array_keys(self::INDEXES) as $index) {
            if (! Schema::hasIndex(self::TABLE, $index)) {
                continue;
            }

            Schema::table(self::TABLE, function (Blueprint $table) use ($index) {
                $table->dropIndex($index);
            });
        }
    }
};

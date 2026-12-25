<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SUMMARY_TABLES = ['order_daily_summaries', 'order_transaction_daily_summaries', 'order_product_daily_summaries'];

    private const SUCCESS_EXIT_CODE = 0;

    public function up(): void
    {
        foreach (self::SUMMARY_TABLES as $table) {
            if (! Schema::hasTable($table)) {
                return;
            }
        }

        if ($this->hasAnySummaryRow()) {
            return;
        }

        if (Artisan::call('reports:rebuild-daily-summaries') !== self::SUCCESS_EXIT_CODE) {
            Log::warning('reports:rebuild-daily-summaries finished with problems; reports build missing days on first view', ['output' => trim(Artisan::output())]);
        }
    }

    public function down(): void {}

    private function hasAnySummaryRow(): bool
    {
        foreach (self::SUMMARY_TABLES as $table) {
            if (DB::table($table)->exists()) {
                return true;
            }
        }

        return false;
    }
};

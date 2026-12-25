<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'ledger_journal_figures';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->unsignedBigInteger('journal_id')->primary();
            $table->string('number', 40)->nullable();
            $table->dateTime('occurred_at');
            $table->string('segment', 64)->nullable();
            $table->string('event', 100);
            $table->string('origin', 16);
            $table->string('source_type', 191)->nullable();
            $table->string('source_id', 64)->nullable();
            $table->boolean('is_active');
            $table->boolean('repeats_money')->default(false);
            $table->boolean('has_revenue_line');
            $table->boolean('has_vendor_line');
            $table->decimal('amount', 30, 12);
            $table->decimal('admin_amount', 30, 12);
            $table->decimal('vendor_line_amount', 30, 12);

            $table->index(['is_active', 'occurred_at', 'segment', 'event', 'origin', 'repeats_money', 'amount'], 'ledger_journal_figures_active_date_index');
            $table->index(['source_type', 'source_id', 'event'], 'ledger_journal_figures_source_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};

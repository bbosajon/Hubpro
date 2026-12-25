<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'ledger_daily_summaries';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::create(self::TABLE, function (Blueprint $table) {
            $table->id();
            $table->date('summary_date');
            $table->string('business_module', 64);
            $table->string('account_code', 32);
            $table->string('account_type', 16);
            $table->string('tag', 64);
            $table->string('origin', 16);
            $table->unsignedInteger('entry_count')->default(0);
            $table->decimal('debit', 30, 12)->default(0);
            $table->decimal('credit', 30, 12)->default(0);
            $table->timestamps();

            $table->unique(['summary_date', 'business_module', 'account_code', 'tag', 'origin'], 'ledger_daily_summaries_dimensions_unique');
            $table->index(['business_module', 'summary_date'], 'ledger_daily_summaries_module_date_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE);
    }
};

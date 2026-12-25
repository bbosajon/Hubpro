<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'ledger_entries';

    private const JOURNAL_AMOUNT_INDEX = 'ledger_entries_journal_amount_index';

    private const JOURNAL_AMOUNT_COLUMNS = ['journal_id', 'account_id', 'debit', 'credit'];

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE) || Schema::hasIndex(self::TABLE, self::JOURNAL_AMOUNT_INDEX)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->index(self::JOURNAL_AMOUNT_COLUMNS, self::JOURNAL_AMOUNT_INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasIndex(self::TABLE, self::JOURNAL_AMOUNT_INDEX)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropIndex(self::JOURNAL_AMOUNT_INDEX);
        });
    }
};

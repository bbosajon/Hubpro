<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'advanced_search_records';

    private const INDEX = 'advanced_search_records_search_text_fulltext';

    public function up(): void
    {
        if (Schema::hasTable(self::TABLE) && Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->dropFullText(self::INDEX));
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(self::TABLE) && ! Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, fn (Blueprint $table) => $table->fullText(['search_text'], self::INDEX));
        }
    }
};

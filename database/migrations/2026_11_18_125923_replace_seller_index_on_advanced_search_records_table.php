<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'advanced_search_records';

    private const OLD_INDEX = 'advanced_search_records_seller_index';

    private const OLD_COLUMNS = ['record_type', 'seller_id'];

    private const NEW_INDEX = 'advanced_search_records_seller_title_index';

    private const NEW_COLUMNS = ['record_type', 'seller_id', 'title'];

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            if (! Schema::hasIndex(self::TABLE, self::NEW_INDEX)) {
                $table->index(self::NEW_COLUMNS, self::NEW_INDEX);
            }

            if (Schema::hasIndex(self::TABLE, self::OLD_INDEX)) {
                $table->dropIndex(self::OLD_INDEX);
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            if (! Schema::hasIndex(self::TABLE, self::OLD_INDEX)) {
                $table->index(self::OLD_COLUMNS, self::OLD_INDEX);
            }

            if (Schema::hasIndex(self::TABLE, self::NEW_INDEX)) {
                $table->dropIndex(self::NEW_INDEX);
            }
        });
    }
};

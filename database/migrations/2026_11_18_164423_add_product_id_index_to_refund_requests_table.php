<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'refund_requests';

    private const INDEXES = [
        'refund_requests_product_id_index' => ['product_id'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            foreach (self::INDEXES as $index => $columns) {
                if (! Schema::hasIndex(self::TABLE, $index)) {
                    $table->index($columns, $index);
                }
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            foreach (array_keys(self::INDEXES) as $index) {
                if (Schema::hasIndex(self::TABLE, $index)) {
                    $table->dropIndex($index);
                }
            }
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'loyalty_point_transactions';

    private const INDEXES = [
        'loyalty_point_transactions_transaction_id_index' => ['transaction_id'],
        'loyalty_point_transactions_reference_index' => ['reference'],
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

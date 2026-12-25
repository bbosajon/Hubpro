<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'products';

    private const COLUMN = 'sold_qty';

    private const INDEX = 'idx_products_status_sold_qty';

    private const DELIVERED = 'delivered';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (! Schema::hasColumn(self::TABLE, self::COLUMN)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->unsignedInteger(self::COLUMN)->default(0)->after('order_count');
            });
        }

        if (! Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->index(['status', self::COLUMN], self::INDEX);
            });
        }

        if (Schema::hasTable('order_details')) {
            $this->backfillSoldQuantity();
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(self::TABLE) && Schema::hasIndex(self::TABLE, self::INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropIndex(self::INDEX);
            });
        }

        if (Schema::hasTable(self::TABLE) && Schema::hasColumn(self::TABLE, self::COLUMN)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropColumn(self::COLUMN);
            });
        }
    }

    private function backfillSoldQuantity(): void
    {
        DB::update(
            'UPDATE products
             JOIN (SELECT product_id, COALESCE(SUM(qty), 0) AS unit_total
                   FROM order_details WHERE delivery_status = ? GROUP BY product_id) AS delivered
               ON delivered.product_id = products.id
             SET products.sold_qty = delivered.unit_total',
            [self::DELIVERED],
        );
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'order_details';

    private const NARROW_INDEX = 'idx_order_details_order_refund_product';

    private const NARROW_COLUMNS = ['order_id', 'refund_request', 'product_id', 'qty', 'price', 'discount'];

    private const WIDE_INDEX = 'idx_order_details_order_promotion_amounts';

    private const WIDE_COLUMNS = ['order_id', 'refund_request', 'promotion_type', 'deal_type', 'product_id', 'qty', 'price', 'discount'];

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (! Schema::hasIndex(self::TABLE, self::WIDE_INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->index(self::WIDE_COLUMNS, self::WIDE_INDEX);
            });
        }

        if (Schema::hasIndex(self::TABLE, self::NARROW_INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropIndex(self::NARROW_INDEX);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (! Schema::hasIndex(self::TABLE, self::NARROW_INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->index(self::NARROW_COLUMNS, self::NARROW_INDEX);
            });
        }

        if (Schema::hasIndex(self::TABLE, self::WIDE_INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table) {
                $table->dropIndex(self::WIDE_INDEX);
            });
        }
    }
};

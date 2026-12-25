<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'products';

    private const NARROW_INDEX = 'idx_products_portfolio';

    private const NARROW_COLUMNS = ['business_module', 'added_by', 'user_id', 'request_status', 'status', 'product_type', 'current_stock'];

    private const WIDE_INDEX = 'idx_products_portfolio_shipping';

    private const WIDE_COLUMNS = ['business_module', 'added_by', 'user_id', 'request_status', 'status', 'product_type', 'current_stock', 'is_shipping_cost_updated'];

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

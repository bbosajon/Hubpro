<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'order_details';

    private const DELIVERED_PRODUCT_ORDERS_INDEX = 'idx_order_details_delivered_product_orders';

    private const DELIVERED_PRODUCT_ORDERS_COLUMNS = ['delivery_status', 'product_id', 'order_id', 'qty', 'price', 'discount'];

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE) || Schema::hasIndex(self::TABLE, self::DELIVERED_PRODUCT_ORDERS_INDEX)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->index(self::DELIVERED_PRODUCT_ORDERS_COLUMNS, self::DELIVERED_PRODUCT_ORDERS_INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasIndex(self::TABLE, self::DELIVERED_PRODUCT_ORDERS_INDEX)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropIndex(self::DELIVERED_PRODUCT_ORDERS_INDEX);
        });
    }
};

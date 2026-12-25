<?php

use App\Models\ProductRetail;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const RETAIL_TABLE = 'products_retail';

    private const COLUMN = 'lowest_variation_stock';

    private const STOCK_TABLE = 'product_stocks';

    private const STOCK_INDEX = 'idx_product_stocks_product_qty';

    private const BACKFILL_CHUNK = 500;

    public function up(): void
    {
        if (Schema::hasTable(self::RETAIL_TABLE) && ! Schema::hasColumn(self::RETAIL_TABLE, self::COLUMN)) {
            Schema::table(self::RETAIL_TABLE, function (Blueprint $table) {
                $table->integer(self::COLUMN)->nullable()->after('variation');
            });
        }

        if (Schema::hasTable(self::RETAIL_TABLE)) {
            $this->backfillLowestVariationStock();
        }

        if (Schema::hasTable(self::STOCK_TABLE) && ! Schema::hasIndex(self::STOCK_TABLE, self::STOCK_INDEX)) {
            Schema::table(self::STOCK_TABLE, function (Blueprint $table) {
                $table->index(['product_id', 'qty'], self::STOCK_INDEX);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable(self::STOCK_TABLE) && Schema::hasIndex(self::STOCK_TABLE, self::STOCK_INDEX)) {
            Schema::table(self::STOCK_TABLE, function (Blueprint $table) {
                $table->dropIndex(self::STOCK_INDEX);
            });
        }

        if (Schema::hasTable(self::RETAIL_TABLE) && Schema::hasColumn(self::RETAIL_TABLE, self::COLUMN)) {
            Schema::table(self::RETAIL_TABLE, function (Blueprint $table) {
                $table->dropColumn(self::COLUMN);
            });
        }
    }

    private function backfillLowestVariationStock(): void
    {
        DB::table(self::RETAIL_TABLE)
            ->select(['id', 'variation'])
            ->whereNotNull('variation')
            ->where('variation', '!=', '[]')
            ->chunkById(self::BACKFILL_CHUNK, function ($rows): void {
                $idsByStock = [];

                foreach ($rows as $row) {
                    $lowestStock = ProductRetail::getLowestVariationStock(variation: $row->variation);

                    if ($lowestStock !== null) {
                        $idsByStock[$lowestStock][] = (int) $row->id;
                    }
                }

                foreach ($idsByStock as $lowestStock => $ids) {
                    DB::table(self::RETAIL_TABLE)->whereIn('id', $ids)->update([self::COLUMN => $lowestStock]);
                }
            });
    }
};

<?php

use App\Enums\BusinessModule;
use App\Traits\MigrationBackupTrait;
use App\Traits\MigrationIndexTrait;
use App\Traits\MigrationReplacementTrait;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    use MigrationBackupTrait;
    use MigrationIndexTrait;
    use MigrationReplacementTrait;

    private const DROP_REDUNDANT_CORE_INDEXES = '2026_10_19_152500_drop_redundant_core_indexes';

    private const ADD_REFUND_ORDER_STATUS_INDEX = '2026_10_20_100000_add_order_status_index_to_refund_requests_table';

    private const ADD_PREVIEW_FILE_INFO = '2026_10_25_110000_add_preview_file_info_to_products_retail_table';

    private const ADD_ORDER_CUSTOMER_AMOUNT_INDEX = '2026_10_29_120000_add_customer_amount_index_to_orders_table';

    private const RECOMPUTE_PRODUCT_RATINGS = '2026_10_29_133740_recompute_product_storefront_ratings';

    private const ADD_PRODUCT_BRAND_VISIBILITY_INDEX = '2026_10_29_160000_add_brand_visibility_index_to_products_table';

    private const RESTORE_PRODUCT_NAME_FULLTEXT = '2026_10_31_120000_restore_products_name_fulltext_index';

    private const ADD_PAYMENT_REQUEST_ATTRIBUTE_INDEX = '2026_11_04_134030_add_attribute_id_index_to_payment_requests_table';

    private const ADD_GUEST_FLAG_TO_VIEWS_AND_SEARCHES = '2026_11_04_143412_add_is_guest_to_product_views_and_customer_searches_tables';

    private const ADD_UNIQUE_REVIEW_REPLIER = '2026_11_04_231948_add_unique_replier_index_to_review_replies_table';

    private const ADD_DASHBOARD_STATISTICS_INDEXES = '2026_11_06_035332_add_dashboard_statistics_indexes';

    private const ADD_ORDER_TRANSACTION_CREATED_INDEX = '2026_11_06_120034_add_created_at_index_to_order_transactions_table';

    private const ADD_CUSTOMER_LIST_INDEXES = '2026_11_07_151407_add_customer_list_indexes_to_users_table';

    private const ADD_DISCOUNTED_UNIT_PRICE = '2026_11_07_154237_add_discounted_unit_price_and_listing_indexes_to_products_table';

    private const ADD_REPORT_COVERING_INDEXES = '2026_11_07_160200_add_report_covering_indexes';

    private const EXTEND_PRODUCT_AGGREGATE_INDEXES = '2026_11_07_165052_extend_product_aggregate_indexes_on_reviews_and_order_details';

    private const ADD_WISHLIST_COUNT = '2026_11_07_180000_add_wishlist_count_to_products_table';

    private const ADD_RATING_SORT_INDEX = '2026_11_07_200000_add_rating_sort_index_to_products_table';

    private const ADD_RETAIL_FEATURED_INDEX = '2026_11_07_220000_add_featured_index_to_products_retail_table';

    private const ADD_MODULE_REQUEST_WISHLIST_INDEX = '2026_11_11_144537_add_module_request_wishlist_index_to_products_table';

    private const ADD_STATUS_HISTORY_INDEX = '2026_11_11_145233_add_status_order_index_to_order_status_histories_table';

    private const ADD_DELIVERED_PRODUCT_AMOUNTS_INDEX = '2026_11_11_165120_add_delivered_product_amounts_index_to_order_details_table';

    private const EXTEND_ORDER_SELLER_SCOPE_INDEX = '2026_11_11_182417_extend_seller_scope_index_on_orders_table';

    private const ADD_CATEGORY_IDS_OWNER_INDEX = '2026_11_12_112731_add_category_ids_owner_index_to_products_table';

    private const ADD_RESTOCK_BUSINESS_MODULE = '2026_11_12_131100_add_business_module_to_restock_products_table';

    private const WISHLIST_UNIQUE_INDEX = 'idx_wishlists_customer_product';

    private const WISHLIST_COLUMNS = ['customer_id', 'product_id'];

    private const REDUNDANT_CORE_INDEXES = [
        'wishlists' => ['idx_wishlists_customer_id_product_id'],
        'order_details' => ['idx_order_details_order', 'idx_order_details_product'],
        'reviews' => ['idx_reviews_customer_id', 'idx_reviews_delivery_man_id'],
        'chattings' => ['idx_chattings_user_id', 'idx_chattings_delivery_man_id'],
        'order_edit_histories' => ['order_edit_histories_order_id_index'],
        'product_views' => ['product_views_customer_id_index'],
        'v2_sidebar_pins' => ['v2_sidebar_pins_user_idx'],
        'ledger_reconciliation_issues' => ['ledger_reconciliation_issues_reconciler_index'],
    ];

    private const NAMED_INDEXES_BY_STEP = [
        self::ADD_REFUND_ORDER_STATUS_INDEX => ['refund_requests' => ['refund_requests_order_id_status_index' => ['order_id', 'status']]],
        self::ADD_ORDER_CUSTOMER_AMOUNT_INDEX => ['orders' => ['idx_orders_customer_id_order_amount' => ['customer_id', 'order_amount']]],
        self::ADD_PRODUCT_BRAND_VISIBILITY_INDEX => ['products' => ['idx_products_brand_id_visibility' => ['brand_id', 'status', 'request_status', 'product_type', 'added_by', 'user_id']]],
        self::ADD_PAYMENT_REQUEST_ATTRIBUTE_INDEX => ['payment_requests' => ['payment_requests_attribute_id_index' => ['attribute_id']]],
        self::ADD_DASHBOARD_STATISTICS_INDEXES => [
            'reviews' => ['idx_reviews_delivery_man_id_status_rating' => ['delivery_man_id', 'status', 'rating']],
            'products' => ['idx_products_business_module_created_at' => ['business_module', 'created_at']],
            'users' => ['idx_users_created_at_email' => ['created_at', 'email']],
        ],
        self::ADD_ORDER_TRANSACTION_CREATED_INDEX => ['order_transactions' => ['idx_order_transactions_created_at' => ['created_at']]],
        self::ADD_CUSTOMER_LIST_INDEXES => ['users' => [
            'idx_users_created_at_id' => ['created_at', 'id'],
            'idx_users_is_active_email' => ['is_active', 'email'],
        ]],
    ];

    private const REPORT_COVERING_INDEXES = [
        'order_details' => ['idx_order_details_order_refund_product' => ['order_id', 'refund_request', 'product_id', 'qty', 'price', 'discount']],
        'products' => [
            'idx_products_type_owner_stock' => ['product_type', 'added_by', 'business_module', 'user_id', 'current_stock'],
            'idx_products_module_owner_created' => ['business_module', 'added_by', 'created_at'],
            'idx_products_portfolio' => ['business_module', 'added_by', 'user_id', 'request_status', 'status', 'product_type', 'current_stock'],
        ],
        'wishlists' => ['idx_wishlists_created_at' => ['created_at']],
        'orders' => [
            'idx_orders_created_participants' => ['created_at', 'business_module', 'order_status', 'is_guest', 'customer_id', 'seller_is', 'seller_id', 'delivery_man_id', 'order_amount'],
            'idx_orders_module_status_created_amounts' => ['business_module', 'order_status', 'created_at', 'seller_is', 'order_amount', 'payment_method', 'init_order_amount'],
        ],
    ];

    private const LATE_NAMED_INDEXES_BY_STEP = [
        self::ADD_MODULE_REQUEST_WISHLIST_INDEX => ['products' => ['idx_products_module_request_wishlist' => ['business_module', 'request_status', 'wishlist_count', 'added_by', 'user_id']]],
        self::ADD_STATUS_HISTORY_INDEX => ['order_status_histories' => ['idx_order_status_histories_status_order_created' => ['status', 'order_id', 'created_at']]],
        self::ADD_DELIVERED_PRODUCT_AMOUNTS_INDEX => ['order_details' => ['idx_order_details_delivered_product_amounts' => ['delivery_status', 'product_id', 'refund_request', 'qty', 'price', 'discount']]],
        self::ADD_CATEGORY_IDS_OWNER_INDEX => ['products' => ['idx_products_category_ids_module_owner' => ['category_ids', 'business_module', 'added_by', 'user_id']]],
    ];

    private const REPLACED_INDEXES_BY_STEP = [
        self::EXTEND_PRODUCT_AGGREGATE_INDEXES => [
            'reviews' => ['idx_reviews_product_id_status' => ['product_id', 'status', 'rating', 'delivery_man_id']],
            'order_details' => ['idx_order_details_product_id_delivery_status' => ['product_id', 'delivery_status', 'qty']],
        ],
        self::ADD_RATING_SORT_INDEX => ['products' => ['idx_products_module_status_rating' => ['business_module', 'status', 'request_status', 'rating_avg', 'rating_count']]],
        self::ADD_RETAIL_FEATURED_INDEX => ['products_retail' => ['idx_products_retail_featured_product' => ['featured', 'product_id']]],
        self::EXTEND_ORDER_SELLER_SCOPE_INDEX => ['orders' => ['orders_scope_seller_index' => ['business_module', 'seller_id', 'order_status', 'seller_is']]],
    ];

    private const PRODUCT_NAME_FULLTEXT = 'ft_products_name';

    private const PRODUCT_ID_RANGE = 10000;

    private const ACTIVE_REVIEW_STATUS = 1;

    private const GUEST_FLAG_SUBJECT_COLUMNS = ['product_views' => 'product_id', 'customer_searches' => 'keyword'];

    private const REVIEW_REPLIER_UNIQUE = 'review_replies_review_replier_unique';

    private const ADMIN_REPLIER = 'admin';

    private const DISCOUNTED_UNIT_PRICE = 'discounted_unit_price';

    private const DISCOUNTED_PRICE_FILL_CHUNK = 50000;

    private const LISTING_INDEXES = [
        'idx_products_module_listing_visibility' => ['business_module', 'status', 'request_status', 'brand_id', 'added_by', 'user_id', 'product_type', 'discount'],
        'idx_products_module_status_name' => ['business_module', 'status', 'request_status', 'name', 'brand_id', 'added_by', 'user_id', 'product_type', 'discounted_unit_price'],
        'idx_products_module_status_discounted_price' => ['business_module', 'status', 'request_status', 'discounted_unit_price', 'brand_id', 'added_by', 'user_id', 'product_type'],
    ];

    private const VISIBILITY_COLUMNS = ['business_module', 'request_status', 'brand_id', 'added_by', 'user_id', 'product_type', 'discount'];

    private const CATEGORY_STATUS_INDEXES = [
        'idx_products_category_id_status' => 'category_id',
        'idx_products_sub_category_id_status' => 'sub_category_id',
        'idx_products_sub_sub_category_id_status' => 'sub_sub_category_id',
    ];

    private const WISHLIST_COUNT_INDEX = 'idx_products_wishlist_count';

    private const RESTOCK_TABLE = 'restock_products';

    private const RESTOCK_MODULE_INDEX = 'idx_restock_products_module_updated';

    private const RESTOCK_FILL_CHUNK = 5000;

    public function up(): void
    {
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::DROP_REDUNDANT_CORE_INDEXES, step: fn () => $this->dropRedundantCoreIndexes());
        $this->addNamedIndexesOfStep(step: self::ADD_REFUND_ORDER_STATUS_INDEX);
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_PREVIEW_FILE_INFO, step: fn () => $this->addPreviewFileInfoColumns());
        $this->addNamedIndexesOfStep(step: self::ADD_ORDER_CUSTOMER_AMOUNT_INDEX);
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::RECOMPUTE_PRODUCT_RATINGS, step: fn () => $this->recomputeProductRatings());
        $this->addNamedIndexesOfStep(step: self::ADD_PRODUCT_BRAND_VISIBILITY_INDEX);
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::RESTORE_PRODUCT_NAME_FULLTEXT, step: fn () => $this->restoreProductNameFulltextIndex());
        $this->addNamedIndexesOfStep(step: self::ADD_PAYMENT_REQUEST_ATTRIBUTE_INDEX);
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_GUEST_FLAG_TO_VIEWS_AND_SEARCHES, step: fn () => $this->addGuestFlagToViewsAndSearches());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_UNIQUE_REVIEW_REPLIER, step: fn () => $this->addUniqueReviewReplier());
        $this->addNamedIndexesOfStep(step: self::ADD_DASHBOARD_STATISTICS_INDEXES);
        $this->addNamedIndexesOfStep(step: self::ADD_ORDER_TRANSACTION_CREATED_INDEX);
        $this->addNamedIndexesOfStep(step: self::ADD_CUSTOMER_LIST_INDEXES);
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_DISCOUNTED_UNIT_PRICE, step: fn () => $this->addDiscountedUnitPrice());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_REPORT_COVERING_INDEXES, step: fn () => $this->addIndexesByTable(indexesByTable: self::REPORT_COVERING_INDEXES));
        $this->replaceIndexesOfStep(step: self::EXTEND_PRODUCT_AGGREGATE_INDEXES);
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_WISHLIST_COUNT, step: fn () => $this->addWishlistCount());
        $this->replaceIndexesOfStep(step: self::ADD_RATING_SORT_INDEX);
        $this->replaceIndexesOfStep(step: self::ADD_RETAIL_FEATURED_INDEX);

        $this->addLateNamedIndexesOfStep(step: self::ADD_MODULE_REQUEST_WISHLIST_INDEX);
        $this->addLateNamedIndexesOfStep(step: self::ADD_STATUS_HISTORY_INDEX);
        $this->addLateNamedIndexesOfStep(step: self::ADD_DELIVERED_PRODUCT_AMOUNTS_INDEX);
        $this->replaceIndexesOfStep(step: self::EXTEND_ORDER_SELLER_SCOPE_INDEX);
        $this->addLateNamedIndexesOfStep(step: self::ADD_CATEGORY_IDS_OWNER_INDEX);
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_RESTOCK_BUSINESS_MODULE, step: fn () => $this->addRestockBusinessModule());
    }

    public function down(): void
    {
        if (Schema::hasColumn(self::RESTOCK_TABLE, 'business_module')) {
            $this->dropIndexNamed(table: self::RESTOCK_TABLE, name: self::RESTOCK_MODULE_INDEX);
            Schema::table(self::RESTOCK_TABLE, fn (Blueprint $table) => $table->dropColumn('business_module'));
        }

        foreach ([...self::LATE_NAMED_INDEXES_BY_STEP, ...self::NAMED_INDEXES_BY_STEP] as $indexesByTable) {
            foreach ($indexesByTable as $table => $indexes) {
                foreach (array_keys($indexes) as $name) {
                    $this->dropIndexNamed(table: $table, name: $name);
                }
            }
        }

        foreach (self::REPORT_COVERING_INDEXES as $table => $indexes) {
            foreach (array_keys($indexes) as $name) {
                $this->dropIndexNamed(table: $table, name: $name);
            }
        }

        if (Schema::hasColumn('products', 'wishlist_count')) {
            $this->dropIndexNamed(table: 'products', name: self::WISHLIST_COUNT_INDEX);
            Schema::table('products', fn (Blueprint $table) => $table->dropColumn('wishlist_count'));
        }

        if (Schema::hasColumn('products', self::DISCOUNTED_UNIT_PRICE)) {
            foreach (['idx_products_module_status_name', 'idx_products_module_status_discounted_price'] as $name) {
                $this->dropIndexNamed(table: 'products', name: $name);
            }

            Schema::table('products', fn (Blueprint $table) => $table->dropColumn(self::DISCOUNTED_UNIT_PRICE));
        }

        $this->dropIndexNamed(table: 'review_replies', name: self::REVIEW_REPLIER_UNIQUE);

        foreach (self::GUEST_FLAG_SUBJECT_COLUMNS as $table => $subjectColumn) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'is_guest')) {
                Schema::table($table, function (Blueprint $blueprint) use ($subjectColumn): void {
                    $blueprint->unique(['customer_id', $subjectColumn]);
                    $blueprint->dropUnique(['customer_id', 'is_guest', $subjectColumn]);
                    $blueprint->dropColumn('is_guest');
                });
            }
        }

        if (Schema::hasColumn('products_retail', 'preview_file_size')) {
            Schema::table('products_retail', fn (Blueprint $table) => $table->dropColumn(['preview_file_size', 'preview_file_mime_type']));
        }
    }

    private function dropIndexNamed(string $table, string $name): void
    {
        if (Schema::hasTable($table) && Schema::hasIndex($table, $name)) {
            DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$name}`");
        }
    }

    private function addNamedIndexesOfStep(string $step): void
    {
        $this->runUnlessReplacedMigrationRan(replacedMigration: $step, step: fn () => $this->addIndexesByTable(indexesByTable: self::NAMED_INDEXES_BY_STEP[$step]));
    }

    private function addLateNamedIndexesOfStep(string $step): void
    {
        $this->runUnlessReplacedMigrationRan(replacedMigration: $step, step: fn () => $this->addIndexesByTable(indexesByTable: self::LATE_NAMED_INDEXES_BY_STEP[$step]));
    }

    private function replaceIndexesOfStep(string $step): void
    {
        $this->runUnlessReplacedMigrationRan(replacedMigration: $step, step: function () use ($step): void {
            foreach (self::REPLACED_INDEXES_BY_STEP[$step] as $table => $indexes) {
                foreach ($indexes as $name => $columns) {
                    $this->replaceIndex(table: $table, name: $name, columns: $columns);
                }
            }
        });
    }

    private function addIndexesByTable(array $indexesByTable): void
    {
        foreach ($indexesByTable as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                $this->addIndexUnlessNamed(table: $table, name: $name, columns: $columns);
            }
        }
    }

    private function dropRedundantCoreIndexes(): void
    {
        $this->makeWishlistPairUnique();

        foreach (self::REDUNDANT_CORE_INDEXES as $table => $indexes) {
            foreach ($indexes as $index) {
                $this->dropIndexIfCovered(table: $table, index: $index, excluded: $indexes);
            }
        }
    }

    private function makeWishlistPairUnique(): void
    {
        if (! Schema::hasTable('wishlists') || ! Schema::hasColumns('wishlists', self::WISHLIST_COLUMNS)) {
            return;
        }

        $index = $this->findIndex(table: 'wishlists', name: self::WISHLIST_UNIQUE_INDEX);

        if ($index === null || $index['unique'] || $index['columns'] !== self::WISHLIST_COLUMNS) {
            return;
        }

        $keptRows = DB::table('wishlists')
            ->selectRaw('`customer_id`, `product_id`, MIN(`id`) AS `kept_id`')
            ->whereNotNull('customer_id')
            ->whereNotNull('product_id')
            ->groupBy('customer_id', 'product_id')
            ->havingRaw('COUNT(*) > 1');

        $duplicateRows = DB::table('wishlists as duplicate')
            ->select('duplicate.*')
            ->joinSub($keptRows, 'kept', function ($join): void {
                $join->on('duplicate.customer_id', '=', 'kept.customer_id')
                    ->on('duplicate.product_id', '=', 'kept.product_id')
                    ->on('duplicate.id', '>', 'kept.kept_id');
            });

        $deleted = 0;
        $isBackedUp = $this->backUpInChunks(
            rows: $duplicateRows,
            table: 'wishlists',
            change: function (Collection $chunk) use (&$deleted): void {
                $deleted += DB::table('wishlists')->whereIn('id', $chunk->pluck('id')->all())->delete();
            },
            idColumn: 'duplicate.id',
        );

        if (! $isBackedUp) {
            Log::warning('wishlists: UNIQUE (customer_id, product_id) skipped, duplicate rows could not be backed up', ['deleted' => $deleted]);

            return;
        }

        Log::info("wishlists: duplicate customer/product rows deleted={$deleted}");

        $this->applyConstraint(
            table: 'wishlists',
            constraint: self::WISHLIST_UNIQUE_INDEX,
            alteration: fn () => DB::statement('ALTER TABLE `wishlists` DROP INDEX `'.self::WISHLIST_UNIQUE_INDEX.'`, ADD UNIQUE `'.self::WISHLIST_UNIQUE_INDEX.'` ('.$this->columnList(columns: self::WISHLIST_COLUMNS).')'),
        );
    }

    private function addPreviewFileInfoColumns(): void
    {
        Schema::table('products_retail', function (Blueprint $table) {
            if (! Schema::hasColumn('products_retail', 'preview_file_size')) {
                $table->unsignedBigInteger('preview_file_size')->nullable()->after('preview_file_storage_type');
            }

            if (! Schema::hasColumn('products_retail', 'preview_file_mime_type')) {
                $table->string('preview_file_mime_type', 100)->nullable()->after('preview_file_size');
            }
        });
    }

    private function recomputeProductRatings(): void
    {
        if (! Schema::hasTable('products') || ! Schema::hasTable('reviews') || ! Schema::hasColumns('products', ['rating_avg', 'rating_count'])) {
            return;
        }

        $firstProductId = DB::table('products')->min('id');
        $lastProductId = DB::table('products')->max('id');

        if ($firstProductId === null) {
            return;
        }

        for ($fromId = (int) $firstProductId; $fromId <= (int) $lastProductId; $fromId += self::PRODUCT_ID_RANGE) {
            $toId = $fromId + self::PRODUCT_ID_RANGE - 1;

            DB::update(
                'UPDATE products
                 LEFT JOIN (
                     SELECT reviews.product_id, TRUNCATE(AVG(reviews.rating), 2) AS rating_average, COUNT(*) AS rating_total
                     FROM reviews
                     WHERE reviews.product_id BETWEEN ? AND ? AND reviews.delivery_man_id IS NULL AND reviews.status = ?
                     GROUP BY reviews.product_id
                 ) AS rated ON rated.product_id = products.id
                 SET products.rating_avg = COALESCE(rated.rating_average, 0),
                     products.rating_count = COALESCE(rated.rating_total, 0)
                 WHERE products.id BETWEEN ? AND ?
                   AND (products.rating_avg <> COALESCE(rated.rating_average, 0)
                     OR products.rating_count <> COALESCE(rated.rating_total, 0))',
                [$fromId, $toId, self::ACTIVE_REVIEW_STATUS, $fromId, $toId],
            );
        }
    }

    private function restoreProductNameFulltextIndex(): void
    {
        if (! Schema::hasTable('products') || Schema::hasIndex('products', self::PRODUCT_NAME_FULLTEXT)) {
            return;
        }

        DB::statement('ALTER TABLE `products` ADD FULLTEXT `'.self::PRODUCT_NAME_FULLTEXT.'` (`name`)');
    }

    private function addGuestFlagToViewsAndSearches(): void
    {
        foreach (self::GUEST_FLAG_SUBJECT_COLUMNS as $tableName => $subjectColumn) {
            if (! Schema::hasTable($tableName) || Schema::hasColumn($tableName, 'is_guest')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($subjectColumn): void {
                $table->boolean('is_guest')->default(false)->after('customer_id');
                $table->unique(['customer_id', 'is_guest', $subjectColumn]);
                $table->dropUnique(['customer_id', $subjectColumn]);
            });
        }
    }

    private function addUniqueReviewReplier(): void
    {
        if (! Schema::hasTable('review_replies') || Schema::hasIndex('review_replies', self::REVIEW_REPLIER_UNIQUE)) {
            return;
        }

        $olderReplies = DB::table('review_replies as older')
            ->select('older.*')
            ->whereExists(function (Builder $query): void {
                $query->selectRaw('1')
                    ->from('review_replies as newer')
                    ->whereColumn('newer.review_id', 'older.review_id')
                    ->whereColumn('newer.added_by', 'older.added_by')
                    ->whereColumn('newer.id', '>', 'older.id')
                    ->where(fn (Builder $replier) => $replier
                        ->where('older.added_by', self::ADMIN_REPLIER)
                        ->orWhereRaw('`newer`.`added_by_id` <=> `older`.`added_by_id`'));
            });

        $isBackedUp = $this->backUpInChunks(
            rows: $olderReplies,
            table: 'review_replies',
            change: fn (Collection $chunk) => DB::table('review_replies')->whereIn('id', $chunk->pluck('id')->all())->delete(),
            idColumn: 'older.id',
        );

        if (! $isBackedUp) {
            Log::warning('review_replies: duplicate replies kept and unique not added, backup failed');

            return;
        }

        Schema::table('review_replies', fn (Blueprint $table) => $table->unique(['review_id', 'added_by', 'added_by_id'], self::REVIEW_REPLIER_UNIQUE));
    }

    private function addDiscountedUnitPrice(): void
    {
        if (! Schema::hasTable('products')) {
            return;
        }

        if (! Schema::hasColumn('products', self::DISCOUNTED_UNIT_PRICE)) {
            Schema::table('products', fn (Blueprint $table) => $table->decimal(self::DISCOUNTED_UNIT_PRICE, 30, 12)->default(0)->after('unit_price'));
        }

        if (! DB::table('products')->where(self::DISCOUNTED_UNIT_PRICE, '<>', 0)->exists()) {
            $this->fillDiscountedUnitPrices();
        }

        foreach (self::LISTING_INDEXES as $name => $columns) {
            $this->replaceIndex(table: 'products', name: $name, columns: $columns);
        }

        foreach (self::CATEGORY_STATUS_INDEXES as $name => $categoryColumn) {
            $this->replaceIndex(table: 'products', name: $name, columns: [$categoryColumn, 'status', ...self::VISIBILITY_COLUMNS]);
        }
    }

    private function fillDiscountedUnitPrices(): void
    {
        $maxId = (int) DB::table('products')->max('id');
        $hasClearance = Schema::hasTable('stock_clearance_products') && Schema::hasTable('stock_clearance_setups');

        for ($fromId = 0; $fromId <= $maxId; $fromId += self::DISCOUNTED_PRICE_FILL_CHUNK) {
            DB::update(
                'UPDATE products '.($hasClearance ? $this->runningClearanceJoin() : '').'
                 SET products.discounted_unit_price = '.$this->discountedPriceSql(hasClearance: $hasClearance).'
                 WHERE products.id > ? AND products.id <= ?',
                [...($hasClearance ? $this->runningClearanceBindings() : []), $fromId, $fromId + self::DISCOUNTED_PRICE_FILL_CHUNK],
            );
        }
    }

    private function runningClearanceJoin(): string
    {
        return "LEFT JOIN (
                SELECT clearance.product_id, clearance.discount_type, clearance.discount_amount
                FROM stock_clearance_products AS clearance
                JOIN stock_clearance_setups AS setup ON setup.id = clearance.setup_id
                WHERE clearance.is_active = 1 AND clearance.added_by IN ('admin', 'vendor')
                  AND setup.is_active = 1 AND DATE(setup.duration_start_date) <= ? AND DATE(setup.duration_end_date) >= ?
                  AND ((setup.offer_active_time = 'specific_time' AND TIME(setup.offer_active_range_start) <= ? AND TIME(setup.offer_active_range_end) >= ?)
                    OR (setup.offer_active_time = 'always' AND setup.offer_active_range_start IS NULL AND setup.offer_active_range_end IS NULL))
            ) AS running_clearance ON running_clearance.product_id = products.id";
    }

    private function runningClearanceBindings(): array
    {
        $now = Carbon::now();

        return [$now->toDateString(), $now->toDateString(), $now->format('H:i:s'), $now->format('H:i:s')];
    }

    private function discountedPriceSql(bool $hasClearance): string
    {
        $productDiscount = "CASE WHEN BINARY products.discount_type = 'percent' THEN products.unit_price * products.discount / 100
            WHEN BINARY products.discount_type = 'flat' THEN products.discount ELSE 0 END";

        if (! $hasClearance) {
            return "products.unit_price - ({$productDiscount})";
        }

        return "products.unit_price - CASE WHEN running_clearance.product_id IS NULL THEN ({$productDiscount})
            ELSE (CASE WHEN BINARY running_clearance.discount_type = 'percentage' THEN products.unit_price * ROUND(running_clearance.discount_amount) / 100
                WHEN BINARY running_clearance.discount_type = 'flat' THEN running_clearance.discount_amount ELSE 0 END) END";
    }

    private function addWishlistCount(): void
    {
        if (! Schema::hasTable('products')) {
            return;
        }

        if (! Schema::hasColumn('products', 'wishlist_count')) {
            Schema::table('products', fn (Blueprint $table) => $table->unsignedInteger('wishlist_count')->default(0)->after('order_count'));
        }

        if (! Schema::hasIndex('products', self::WISHLIST_COUNT_INDEX)) {
            Schema::table('products', fn (Blueprint $table) => $table->index(['wishlist_count', 'id'], self::WISHLIST_COUNT_INDEX));
        }

        if (Schema::hasTable('wishlists')) {
            DB::statement('UPDATE products JOIN (SELECT product_id, COUNT(*) AS total FROM wishlists GROUP BY product_id) AS saved ON saved.product_id = products.id SET products.wishlist_count = saved.total');
        }
    }

    private function addRestockBusinessModule(): void
    {
        if (! Schema::hasTable(self::RESTOCK_TABLE)) {
            return;
        }

        if (! Schema::hasColumn(self::RESTOCK_TABLE, 'business_module')) {
            Schema::table(self::RESTOCK_TABLE, fn (Blueprint $table) => $table->string('business_module', 20)->default(BusinessModule::RETAIL)->after('product_id'));
        }

        $maxId = (int) DB::table(self::RESTOCK_TABLE)->max('id');

        for ($fromId = 0; $fromId < $maxId; $fromId += self::RESTOCK_FILL_CHUNK) {
            DB::update(
                'UPDATE restock_products
                 LEFT JOIN products ON products.id = restock_products.product_id
                 SET restock_products.business_module = COALESCE(products.business_module, ?)
                 WHERE restock_products.id > ? AND restock_products.id <= ?',
                [BusinessModule::RETAIL, $fromId, $fromId + self::RESTOCK_FILL_CHUNK],
            );
        }

        if (! Schema::hasIndex(self::RESTOCK_TABLE, self::RESTOCK_MODULE_INDEX)) {
            Schema::table(self::RESTOCK_TABLE, fn (Blueprint $table) => $table->index(['business_module', 'updated_at'], self::RESTOCK_MODULE_INDEX));
        }
    }
};

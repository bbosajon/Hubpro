<?php

use App\Traits\MigrationIndexTrait;
use App\Traits\MigrationReplacementTrait;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    use MigrationIndexTrait;
    use MigrationReplacementTrait;

    private const CREATE_ORDER_DAILY_SUMMARIES = '2026_11_06_120033_create_order_daily_summaries_table';

    private const CREATE_ORDER_TRANSACTION_DAILY_SUMMARIES = '2026_11_06_120034_create_order_transaction_daily_summaries_table';

    private const ADD_STATUS_SCOPE_INDEXES = '2026_11_06_124910_add_status_scope_indexes_to_daily_summary_tables';

    private const MARK_UNLINKED_BUSINESS_MODULE = '2026_11_06_124911_mark_unlinked_business_module_in_order_transaction_daily_summaries';

    private const ADD_REPORT_FIGURES = '2026_11_07_160000_add_report_figures_to_order_daily_summaries_table';

    private const CREATE_ORDER_PRODUCT_DAILY_SUMMARIES = '2026_11_07_160100_create_order_product_daily_summaries_table';

    private const ADD_EARNING_FIGURES = '2026_11_07_170000_add_earning_figures_to_order_daily_summaries_table';

    private const CREATE_PRODUCT_PORTFOLIO_COUNTS = '2026_11_07_180100_create_product_portfolio_counts_table';

    private const CREATE_PRODUCT_CATEGORY_FACET_COUNTS = '2026_11_07_210000_create_product_category_facet_counts_table';

    private const ADD_FACET_REVIEW_FIGURES = '2026_11_07_220000_add_review_figures_to_product_category_facet_counts_table';

    private const ADD_FACET_OWNER_INDEX = '2026_11_11_144235_add_owner_index_to_product_category_facet_counts_table';

    private const ADD_VENDOR_EARNING_FIGURES = '2026_11_11_171500_add_vendor_earning_figures_to_order_daily_summaries_table';

    private const ADD_PAYMENT_AND_EXPENSE_FIGURES = '2026_11_12_113340_add_report_figures_to_order_daily_summaries_table';

    private const ORDER_SUMMARIES = 'order_daily_summaries';

    private const TRANSACTION_SUMMARIES = 'order_transaction_daily_summaries';

    private const PRODUCT_SUMMARIES = 'order_product_daily_summaries';

    private const PORTFOLIO_COUNTS = 'product_portfolio_counts';

    private const FACET_COUNTS = 'product_category_facet_counts';

    private const UNLINKED_BUSINESS_MODULE = 'none';

    private const STATUS_SCOPE_INDEXES = [
        self::ORDER_SUMMARIES => ['order_daily_summaries_seller_payment_date_index' => ['seller_is', 'payment_status', 'summary_date']],
        self::TRANSACTION_SUMMARIES => ['order_transaction_daily_summaries_seller_status_date_index' => ['seller_is', 'status', 'summary_date']],
    ];

    private const REPORT_MONEY_COLUMNS = ['refund_amount', 'tax_amount', 'shipping_amount', 'discount_amount', 'coupon_discount_amount', 'item_amount', 'refunded_item_amount', 'item_discount_amount', 'campaign_item_amount'];

    private const REPORT_COUNT_COLUMNS = ['coupon_order_count', 'customer_order_count', 'item_line_count', 'item_order_count', 'item_quantity', 'item_discount_order_count'];

    private const EARNING_COLUMNS = ['admin_in_house_earning', 'admin_commission_earning', 'admin_shipping_earning', 'admin_discount_given'];

    private const VENDOR_EARNING_COLUMNS = ['vendor_order_earning', 'vendor_shipping_earning', 'vendor_discount_given', 'vendor_sellerwise_shipping_earning', 'vendor_deliveryman_incentive', 'vendor_borne_discount'];

    private const VENDOR_LAST_ORDER_COLUMN = 'vendor_last_order_at';

    private const PAYMENT_AND_EXPENSE_COUNT_COLUMNS = ['accepted_refund_count', 'accepted_refund_order_count', 'expense_order_count'];

    private const PAYMENT_AND_EXPENSE_AMOUNT_COLUMNS = [
        'referral_discount', 'cash_payment', 'wallet_payment', 'offline_payment', 'digital_payment', 'vendor_sale_earning',
        'expense_referral_discount', 'expense_free_shipping_discount', 'expense_inhouse_coupon_discount',
        'expense_admin_seller_coupon_discount', 'expense_admin_other_coupon_discount',
    ];

    private const FACET_CATEGORY_INDEXES = [
        'category_id' => 'idx_products_category_id_status',
        'sub_category_id' => 'idx_products_sub_category_id_status',
        'sub_sub_category_id' => 'idx_products_sub_sub_category_id_status',
    ];

    private const FACET_OWNER_INDEX = 'product_category_facet_counts_owner_index';

    public function up(): void
    {
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::CREATE_ORDER_DAILY_SUMMARIES, step: fn () => $this->createOrderDailySummaries());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::CREATE_ORDER_TRANSACTION_DAILY_SUMMARIES, step: fn () => $this->createOrderTransactionDailySummaries());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_STATUS_SCOPE_INDEXES, step: function (): void {
            foreach (self::STATUS_SCOPE_INDEXES as $table => $indexes) {
                foreach ($indexes as $name => $columns) {
                    $this->addIndexUnlessNamed(table: $table, name: $name, columns: $columns);
                }
            }
        });
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::MARK_UNLINKED_BUSINESS_MODULE, step: fn () => $this->markUnlinkedBusinessModule());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_REPORT_FIGURES, step: fn () => $this->addOrderSummaryColumns(
            markerColumn: 'refund_amount',
            decimalColumns: self::REPORT_MONEY_COLUMNS,
            countColumns: self::REPORT_COUNT_COLUMNS,
            isCountFirst: false,
        ));
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::CREATE_ORDER_PRODUCT_DAILY_SUMMARIES, step: fn () => $this->createOrderProductDailySummaries());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_EARNING_FIGURES, step: fn () => $this->addOrderSummaryColumns(
            markerColumn: 'admin_in_house_earning',
            decimalColumns: self::EARNING_COLUMNS,
            countColumns: [],
            isCountFirst: false,
        ));
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::CREATE_PRODUCT_PORTFOLIO_COUNTS, step: fn () => $this->createProductPortfolioCounts());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::CREATE_PRODUCT_CATEGORY_FACET_COUNTS, step: fn () => $this->createProductCategoryFacetCounts());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_FACET_REVIEW_FIGURES, step: fn () => $this->addFacetReviewFigures());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_FACET_OWNER_INDEX, step: fn () => $this->addIndexUnlessNamed(
            table: self::FACET_COUNTS,
            name: self::FACET_OWNER_INDEX,
            columns: ['category_column', 'business_module', 'added_by', 'user_id'],
        ));
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_VENDOR_EARNING_FIGURES, step: fn () => $this->addVendorEarningFigures());
        $this->runUnlessReplacedMigrationRan(replacedMigration: self::ADD_PAYMENT_AND_EXPENSE_FIGURES, step: fn () => $this->addOrderSummaryColumns(
            markerColumn: 'expense_order_count',
            decimalColumns: self::PAYMENT_AND_EXPENSE_AMOUNT_COLUMNS,
            countColumns: self::PAYMENT_AND_EXPENSE_COUNT_COLUMNS,
            isCountFirst: true,
        ));
    }

    public function down(): void
    {
        foreach ([self::FACET_COUNTS, self::PORTFOLIO_COUNTS, self::PRODUCT_SUMMARIES, self::TRANSACTION_SUMMARIES, self::ORDER_SUMMARIES] as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function createOrderDailySummaries(): void
    {
        if (Schema::hasTable(self::ORDER_SUMMARIES)) {
            return;
        }

        Schema::create(self::ORDER_SUMMARIES, function (Blueprint $table) {
            $table->id();
            $table->date('summary_date');
            $table->string('business_module', 20);
            $table->string('seller_is', 191);
            $table->unsignedBigInteger('seller_id')->default(0);
            $table->string('order_status', 50);
            $table->string('payment_status', 15);
            $table->unsignedInteger('order_count')->default(0);
            $table->decimal('order_amount', 30, 12)->default(0);
            $table->timestamps();
            $table->unique(['summary_date', 'business_module', 'seller_is', 'seller_id', 'order_status', 'payment_status'], 'order_daily_summaries_dimensions_unique');
            $table->index(['seller_is', 'business_module', 'summary_date'], 'order_daily_summaries_scope_date_index');
            $table->index(['seller_id', 'summary_date'], 'order_daily_summaries_seller_date_index');
        });
    }

    private function createOrderTransactionDailySummaries(): void
    {
        if (Schema::hasTable(self::TRANSACTION_SUMMARIES)) {
            return;
        }

        Schema::create(self::TRANSACTION_SUMMARIES, function (Blueprint $table) {
            $table->id();
            $table->date('summary_date');
            $table->string('business_module', 20)->nullable();
            $table->string('seller_is', 191);
            $table->unsignedBigInteger('seller_id')->default(0);
            $table->string('status', 191);
            $table->unsignedInteger('transaction_count')->default(0);
            $table->decimal('seller_amount', 30, 12)->default(0);
            $table->decimal('admin_commission', 30, 12)->default(0);
            $table->timestamps();
            $table->unique(['summary_date', 'business_module', 'seller_is', 'seller_id', 'status'], 'order_transaction_daily_summaries_dimensions_unique');
            $table->index(['seller_is', 'business_module', 'summary_date'], 'order_transaction_daily_summaries_scope_date_index');
            $table->index(['seller_id', 'summary_date'], 'order_transaction_daily_summaries_seller_date_index');
        });
    }

    private function markUnlinkedBusinessModule(): void
    {
        if (! Schema::hasTable(self::TRANSACTION_SUMMARIES)) {
            return;
        }

        DB::table(self::TRANSACTION_SUMMARIES)->whereNull('business_module')->update(['business_module' => self::UNLINKED_BUSINESS_MODULE]);
        Schema::table(self::TRANSACTION_SUMMARIES, fn (Blueprint $table) => $table->string('business_module', 20)->nullable(false)->change());
    }

    private function addOrderSummaryColumns(string $markerColumn, array $decimalColumns, array $countColumns, bool $isCountFirst): void
    {
        if (! Schema::hasTable(self::ORDER_SUMMARIES) || Schema::hasColumn(self::ORDER_SUMMARIES, $markerColumn)) {
            return;
        }

        Schema::table(self::ORDER_SUMMARIES, function (Blueprint $table) use ($decimalColumns, $countColumns, $isCountFirst) {
            $addDecimals = function () use ($table, $decimalColumns): void {
                foreach ($decimalColumns as $column) {
                    $table->decimal($column, 30, 12)->default(0);
                }
            };
            $addCounts = function () use ($table, $countColumns): void {
                foreach ($countColumns as $column) {
                    $table->unsignedBigInteger($column)->default(0);
                }
            };

            $isCountFirst ? $addCounts() : $addDecimals();
            $isCountFirst ? $addDecimals() : $addCounts();
        });

        DB::table(self::ORDER_SUMMARIES)->truncate();
    }

    private function addVendorEarningFigures(): void
    {
        if (! Schema::hasTable(self::ORDER_SUMMARIES) || Schema::hasColumn(self::ORDER_SUMMARIES, self::VENDOR_LAST_ORDER_COLUMN)) {
            return;
        }

        Schema::table(self::ORDER_SUMMARIES, function (Blueprint $table) {
            foreach (self::VENDOR_EARNING_COLUMNS as $column) {
                $table->decimal($column, 30, 12)->default(0);
            }

            $table->timestamp(self::VENDOR_LAST_ORDER_COLUMN)->nullable();
        });

        DB::table(self::ORDER_SUMMARIES)->truncate();
    }

    private function createOrderProductDailySummaries(): void
    {
        if (Schema::hasTable(self::PRODUCT_SUMMARIES)) {
            return;
        }

        Schema::create(self::PRODUCT_SUMMARIES, function (Blueprint $table) {
            $table->id();
            $table->date('summary_date');
            $table->string('business_module', 20);
            $table->string('seller_is', 191);
            $table->unsignedBigInteger('seller_id')->default(0);
            $table->string('order_status', 50);
            $table->unsignedBigInteger('product_id')->default(0);
            $table->text('product_name')->nullable()->collation('utf8mb4_bin');
            $table->unsignedBigInteger('line_seller_id')->nullable();
            $table->unsignedInteger('order_count')->default(0);
            $table->unsignedBigInteger('quantity')->default(0);
            $table->decimal('sales', 30, 12)->default(0);
            $table->decimal('revenue', 30, 12)->default(0);
            $table->decimal('cost', 30, 12)->default(0);
            $table->timestamps();
            $table->unique(['summary_date', 'business_module', 'seller_is', 'seller_id', 'order_status', 'product_id'], 'order_product_daily_summaries_dimensions_unique');
            $table->index(['summary_date', 'order_status', 'product_id'], 'order_product_daily_summaries_date_status_product_index');
            $table->index(['seller_id', 'summary_date'], 'order_product_daily_summaries_seller_date_index');
        });
    }

    private function createProductPortfolioCounts(): void
    {
        if (Schema::hasTable(self::PORTFOLIO_COUNTS)) {
            return;
        }

        Schema::create(self::PORTFOLIO_COUNTS, function (Blueprint $table) {
            $table->id();
            $table->string('business_module', 20)->nullable();
            $table->string('added_by', 191)->nullable();
            $table->bigInteger('user_id')->nullable();
            $table->tinyInteger('request_status')->nullable();
            $table->tinyInteger('status')->nullable();
            $table->string('product_type', 20)->nullable();
            $table->tinyInteger('is_out_of_stock')->nullable();
            $table->unsignedInteger('product_count')->default(0);
            $table->timestamps();
            $table->index(['business_module', 'added_by', 'user_id'], 'product_portfolio_counts_scope_index');
        });
    }

    private function createProductCategoryFacetCounts(): void
    {
        if (Schema::hasTable(self::FACET_COUNTS)) {
            return;
        }

        Schema::create(self::FACET_COUNTS, function (Blueprint $table) {
            $table->id();
            $table->string('category_column', 30);
            $table->unsignedBigInteger('category_id')->nullable();
            $table->string('business_module', 20);
            $table->tinyInteger('status');
            $table->tinyInteger('request_status');
            $table->bigInteger('brand_id')->nullable();
            $table->string('added_by', 191)->nullable();
            $table->bigInteger('user_id')->nullable();
            $table->string('product_type', 20);
            $table->unsignedInteger('product_count')->default(0);
            $table->unsignedInteger('discounted_count')->default(0);
            $table->unsignedInteger('non_zero_discount_count')->default(0);
            $table->index(['category_column', 'category_id'], 'product_category_facet_counts_category_index');
        });

        foreach (self::FACET_CATEGORY_INDEXES as $column => $index) {
            $countedRows = $column === 'category_id' ? '' : "WHERE {$column} > 0";

            DB::statement(
                'INSERT INTO '.self::FACET_COUNTS." (category_column, category_id, business_module, status, request_status, brand_id, added_by, user_id, product_type, product_count, discounted_count, non_zero_discount_count)
                 SELECT '{$column}', {$column}, business_module, status, request_status, brand_id, added_by, user_id, product_type, COUNT(*), SUM(discount > 0), SUM(discount <> 0)
                 FROM products FORCE INDEX ({$index})
                 {$countedRows}
                 GROUP BY {$column}, business_module, status, request_status, brand_id, added_by, user_id, product_type"
            );
        }
    }

    private function addFacetReviewFigures(): void
    {
        if (! Schema::hasTable(self::FACET_COUNTS) || Schema::hasColumn(self::FACET_COUNTS, 'review_count')) {
            return;
        }

        Schema::table(self::FACET_COUNTS, function (Blueprint $table) {
            $table->unsignedInteger('review_count')->default(0)->after('non_zero_discount_count');
            $table->bigInteger('rating_sum')->default(0)->after('review_count');
            $table->unsignedInteger('positive_review_count')->default(0)->after('rating_sum');
        });

        DB::transaction(function (): void {
            DB::table(self::FACET_COUNTS)->delete();

            foreach (self::FACET_CATEGORY_INDEXES as $column => $index) {
                $countedRows = $column === 'category_id' ? '' : "WHERE products.{$column} > 0";

                DB::statement(
                    'INSERT INTO '.self::FACET_COUNTS." (category_column, category_id, business_module, status, request_status, brand_id, added_by, user_id, product_type, product_count, discounted_count, non_zero_discount_count, review_count, rating_sum, positive_review_count)
                     SELECT '{$column}', products.{$column}, products.business_module, products.status, products.request_status, products.brand_id, products.added_by, products.user_id, products.product_type,
                        COUNT(*), SUM(products.discount > 0), SUM(products.discount <> 0),
                        COALESCE(SUM(product_reviews.review_count), 0), COALESCE(SUM(product_reviews.rating_sum), 0), COALESCE(SUM(product_reviews.positive_review_count), 0)
                     FROM products FORCE INDEX ({$index})
                     LEFT JOIN (
                        SELECT reviews.product_id, COUNT(*) AS review_count, COALESCE(SUM(reviews.rating), 0) AS rating_sum, COUNT(CASE WHEN reviews.rating >= 4 THEN 1 END) AS positive_review_count
                        FROM reviews
                        WHERE reviews.status = 1
                        GROUP BY reviews.product_id
                     ) AS product_reviews ON product_reviews.product_id = products.id
                     {$countedRows}
                     GROUP BY products.{$column}, products.business_module, products.status, products.request_status, products.brand_id, products.added_by, products.user_id, products.product_type"
                );
            }
        });
    }
};

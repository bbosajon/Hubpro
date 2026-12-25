<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLE = 'product_category_facet_counts';

    private const OWNER_FIGURES_INDEX = 'product_category_facet_counts_owner_figures_index';

    private const OWNER_FIGURES_COLUMNS = [
        'category_column',
        'business_module',
        'added_by',
        'user_id',
        'status',
        'request_status',
        'product_type',
        'brand_id',
        'product_count',
        'review_count',
        'rating_sum',
        'positive_review_count',
    ];

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE) || Schema::hasIndex(self::TABLE, self::OWNER_FIGURES_INDEX)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->index(self::OWNER_FIGURES_COLUMNS, self::OWNER_FIGURES_INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE) || ! Schema::hasIndex(self::TABLE, self::OWNER_FIGURES_INDEX)) {
            return;
        }

        Schema::table(self::TABLE, function (Blueprint $table) {
            $table->dropIndex(self::OWNER_FIGURES_INDEX);
        });
    }
};

<?php

namespace App\Services\New;

use App\Models\ProductCategoryFacetCount;
use App\Services\BaseService;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

class ProductCategoryFacetCountService extends BaseService
{
    public const TABLE = 'product_category_facet_counts';

    public const CATEGORY_COLUMN_INDEXES = [
        'category_id' => 'idx_products_category_id_status',
        'sub_category_id' => 'idx_products_sub_category_id_status',
        'sub_sub_category_id' => 'idx_products_sub_sub_category_id_status',
    ];

    public const WHOLE_CATALOG_CATEGORY_COLUMN = 'category_id';

    public const VISIBILITY_COLUMNS = ['business_module', 'status', 'request_status', 'brand_id', 'added_by', 'user_id', 'product_type'];

    public const SOURCE_COLUMNS = ['category_id', 'sub_category_id', 'sub_sub_category_id', 'business_module', 'status', 'request_status', 'brand_id', 'added_by', 'user_id', 'product_type', 'discount'];

    public const FIGURE_COLUMNS = ['product_count', 'discounted_count', 'non_zero_discount_count', 'review_count', 'rating_sum', 'positive_review_count'];

    public const REVIEW_SOURCE_COLUMNS = ['product_id', 'status', 'rating'];

    public const REVIEW_STATUS_ACTIVE = 1;

    public const POSITIVE_REVIEW_RATING = 4;

    private const SOURCE_FIGURES = 'COUNT(*) AS product_count, SUM(products.discount > 0) AS discounted_count, SUM(products.discount <> 0) AS non_zero_discount_count, COALESCE(SUM(product_reviews.review_count), 0) AS review_count, COALESCE(SUM(product_reviews.rating_sum), 0) AS rating_sum, COALESCE(SUM(product_reviews.positive_review_count), 0) AS positive_review_count';

    public const PRODUCT_REVIEW_FIGURES = 'COUNT(*) AS review_count, COALESCE(SUM(reviews.rating), 0) AS rating_sum, COUNT(CASE WHEN reviews.rating >= ? THEN 1 END) AS positive_review_count';

    private const INSERT_CHUNK_SIZE = 1000;

    private const TRANSACTION_ATTEMPTS = 3;

    public function __construct(ProductCategoryFacetCount $productCategoryFacetCount)
    {
        parent::__construct($productCategoryFacetCount);
    }

    public function rebuild(): int
    {
        $changedGroups = 0;

        foreach (array_keys(self::CATEGORY_COLUMN_INDEXES) as $categoryColumn) {
            $changedGroups += DB::transaction(
                callback: fn (): int => $this->replaceGroups(categoryColumn: $categoryColumn, categoryIds: null),
                attempts: self::TRANSACTION_ATTEMPTS,
            );
        }

        return $changedGroups;
    }

    public function refreshCategories(array $categoryIdsByColumn): int
    {
        $categoryIdsByColumn = array_filter(array_map(
            fn (string $categoryColumn): array => $this->countedCategoryIds(categoryColumn: $categoryColumn, categoryIds: $categoryIdsByColumn[$categoryColumn] ?? []),
            array_combine(array_keys(self::CATEGORY_COLUMN_INDEXES), array_keys(self::CATEGORY_COLUMN_INDEXES)),
        ));

        if ($categoryIdsByColumn === []) {
            return 0;
        }

        if (! $this->query()->exists()) {
            return $this->rebuild();
        }

        $changedGroups = 0;

        foreach ($categoryIdsByColumn as $categoryColumn => $categoryIds) {
            $changedGroups += DB::transaction(
                callback: fn (): int => $this->replaceGroups(categoryColumn: $categoryColumn, categoryIds: $categoryIds),
                attempts: self::TRANSACTION_ATTEMPTS,
            );
        }

        return $changedGroups;
    }

    private function countedCategoryIds(string $categoryColumn, array $categoryIds): array
    {
        $isUncategorizedCounted = $categoryColumn === self::WHOLE_CATALOG_CATEGORY_COLUMN;
        $countedIds = [];

        foreach ($categoryIds as $categoryId) {
            $categoryId = $categoryId === null ? null : (int) $categoryId;

            if ($isUncategorizedCounted || $categoryId > 0) {
                $countedIds[$categoryId === null ? 'null' : (string) $categoryId] = $categoryId;
            }
        }

        return array_values($countedIds);
    }

    private function replaceGroups(string $categoryColumn, ?array $categoryIds): int
    {
        $summaryQuery = $this->query()->toBase()
            ->where('category_column', $categoryColumn)
            ->when($categoryIds !== null, fn (QueryBuilder $builder) => $this->whereCategoryIn(query: $builder, column: 'category_id', categoryIds: $categoryIds));

        $previousGroups = $this->keyGroups(groups: (clone $summaryQuery)
            ->lockForUpdate()
            ->get(['category_id', ...self::VISIBILITY_COLUMNS, ...self::FIGURE_COLUMNS])
            ->map(fn (object $row): array => (array) $row)
            ->all());

        (clone $summaryQuery)->delete();

        $productCategoryColumn = 'products.'.$categoryColumn;
        $productVisibilityColumns = array_map(fn (string $column): string => 'products.'.$column, self::VISIBILITY_COLUMNS);

        $groups = $this->sourceQuery(categoryColumn: $categoryColumn)
            ->leftJoinSub($this->productReviewFigures(categoryColumn: $categoryColumn, categoryIds: $categoryIds), 'product_reviews', 'product_reviews.product_id', '=', 'products.id')
            ->when($categoryIds !== null, fn (QueryBuilder $builder) => $this->whereCategoryIn(query: $builder, column: $productCategoryColumn, categoryIds: $categoryIds))
            ->when($categoryColumn !== self::WHOLE_CATALOG_CATEGORY_COLUMN, fn (QueryBuilder $builder) => $builder->where($productCategoryColumn, '>', 0))
            ->selectRaw("{$productCategoryColumn} AS category_id")
            ->addSelect($productVisibilityColumns)
            ->selectRaw(self::SOURCE_FIGURES)
            ->groupBy([$productCategoryColumn, ...$productVisibilityColumns])
            ->get()
            ->map(fn (object $row): array => ['category_column' => $categoryColumn, ...(array) $row])
            ->all();

        foreach (array_chunk($groups, self::INSERT_CHUNK_SIZE) as $chunk) {
            $this->query()->toBase()->insert($chunk);
        }

        $currentGroups = $this->keyGroups(groups: $groups);

        return count(array_diff_assoc($previousGroups, $currentGroups)) + count(array_diff_key($currentGroups, $previousGroups));
    }

    private function sourceQuery(string $categoryColumn): QueryBuilder
    {
        return DB::table('products')->forceIndex(self::CATEGORY_COLUMN_INDEXES[$categoryColumn]);
    }

    private function productReviewFigures(string $categoryColumn, ?array $categoryIds): QueryBuilder
    {
        if ($categoryIds === null) {
            return DB::table('reviews')
                ->selectRaw('reviews.product_id, '.self::PRODUCT_REVIEW_FIGURES, [self::POSITIVE_REVIEW_RATING])
                ->where('reviews.status', self::REVIEW_STATUS_ACTIVE)
                ->groupBy('reviews.product_id');
        }

        return $this->whereCategoryIn(
            query: DB::table('products', 'reviewed_products')
                ->forceIndex(self::CATEGORY_COLUMN_INDEXES[$categoryColumn])
                ->join('reviews', fn (JoinClause $join) => $join
                    ->on('reviews.product_id', '=', 'reviewed_products.id')
                    ->where('reviews.status', self::REVIEW_STATUS_ACTIVE))
                ->selectRaw('reviewed_products.id AS product_id, '.self::PRODUCT_REVIEW_FIGURES, [self::POSITIVE_REVIEW_RATING])
                ->groupBy('reviewed_products.id'),
            column: 'reviewed_products.'.$categoryColumn,
            categoryIds: $categoryIds,
        );
    }

    /**
     * @return array<string, string>
     */
    private function keyGroups(array $groups): array
    {
        $keyed = [];

        foreach ($groups as $group) {
            $key = json_encode(array_map(
                fn (string $column): ?string => $group[$column] === null ? null : (string) $group[$column],
                ['category_id', ...self::VISIBILITY_COLUMNS],
            ));
            $keyed[$key] = implode('|', array_map(fn (string $column): int => (int) $group[$column], self::FIGURE_COLUMNS));
        }

        return $keyed;
    }

    private function whereCategoryIn(QueryBuilder $query, string $column, array $categoryIds): QueryBuilder
    {
        $knownCategoryIds = array_values(array_filter($categoryIds, fn (?int $categoryId): bool => $categoryId !== null));

        return $query->where(fn (QueryBuilder $categories) => $categories
            ->when($knownCategoryIds !== [], fn (QueryBuilder $builder) => $builder->orWhereIn($column, $knownCategoryIds))
            ->when(in_array(null, $categoryIds, true), fn (QueryBuilder $builder) => $builder->orWhereNull($column)));
    }
}

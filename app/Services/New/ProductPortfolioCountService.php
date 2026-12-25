<?php

namespace App\Services\New;

use App\Models\ProductPortfolioCount;
use App\Services\BaseService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ProductPortfolioCountService extends BaseService
{
    public const MAX_AGE_SECONDS = 3600;

    public const SOURCE_COLUMNS = ['business_module', 'added_by', 'user_id', 'request_status', 'status', 'product_type', 'current_stock'];

    private const FIGURE_EXPRESSIONS = [
        'total' => 'product_count',
        'inhouse' => "CASE WHEN added_by = '".ProductService::ADDED_BY_ADMIN."' THEN product_count ELSE 0 END",
        'vendor' => "CASE WHEN added_by = '".ProductService::ADDED_BY_SELLER."' THEN product_count ELSE 0 END",
        'pending' => 'CASE WHEN request_status = '.ProductService::REQUEST_STATUS_PENDING.' THEN product_count ELSE 0 END',
        'active' => 'CASE WHEN status = 1 AND request_status = '.ProductService::REQUEST_STATUS_APPROVED.' THEN product_count ELSE 0 END',
        'inactive' => 'CASE WHEN status = 0 AND request_status = '.ProductService::REQUEST_STATUS_APPROVED.' THEN product_count ELSE 0 END',
        'denied' => 'CASE WHEN request_status = '.ProductService::REQUEST_STATUS_DENIED.' THEN product_count ELSE 0 END',
        'physical' => "CASE WHEN product_type = '".ProductService::PRODUCT_TYPE_PHYSICAL."' THEN product_count ELSE 0 END",
        'digital' => "CASE WHEN product_type <> '".ProductService::PRODUCT_TYPE_PHYSICAL."' THEN product_count ELSE 0 END",
        'out_of_stock' => 'CASE WHEN status = 1 AND request_status = '.ProductService::REQUEST_STATUS_APPROVED." AND product_type = '".ProductService::PRODUCT_TYPE_PHYSICAL."' AND is_out_of_stock = 1 THEN product_count ELSE 0 END",
    ];

    public function __construct(ProductPortfolioCount $productPortfolioCount)
    {
        parent::__construct($productPortfolioCount);
    }

    public function getCounts(?string $businessModule = null, ?int $sellerId = null, ?string $addedBy = null): array
    {
        if (! $this->model->newQuery()->exists()) {
            $this->rebuild();
        }

        $query = $this->model->newQuery()
            ->when($businessModule !== null, fn (Builder $builder) => $builder->where('business_module', $businessModule))
            ->when($sellerId !== null, fn (Builder $builder) => $builder->where('added_by', ProductService::ADDED_BY_SELLER)->where('user_id', $sellerId))
            ->when($addedBy !== null, fn (Builder $builder) => $builder->where('added_by', $addedBy));

        foreach (self::FIGURE_EXPRESSIONS as $key => $expression) {
            $query->selectRaw("COALESCE(SUM({$expression}), 0) AS {$key}");
        }

        return array_map(fn (mixed $value): int => (int) $value, (array) $query->toBase()->first());
    }

    public function countVendorsWithApprovedProducts(?string $businessModule = null): int
    {
        if (! $this->model->newQuery()->exists()) {
            $this->rebuild();
        }

        return $this->model->newQuery()
            ->where('added_by', ProductService::ADDED_BY_SELLER)
            ->where('request_status', ProductService::REQUEST_STATUS_APPROVED)
            ->where('product_count', '>', 0)
            ->when($businessModule !== null, fn (Builder $builder) => $builder->where('business_module', $businessModule))
            ->distinct()
            ->count('user_id');
    }

    public function getVendorIdsWithApprovedProducts(?string $businessModule = null): array
    {
        if (! $this->model->newQuery()->exists()) {
            $this->rebuild();
        }

        return $this->model->newQuery()
            ->where('added_by', ProductService::ADDED_BY_SELLER)
            ->where('request_status', ProductService::REQUEST_STATUS_APPROVED)
            ->where('product_count', '>', 0)
            ->when($businessModule !== null, fn (Builder $builder) => $builder->where('business_module', $businessModule))
            ->distinct()
            ->pluck('user_id')
            ->map(fn (mixed $userId): int => (int) $userId)
            ->all();
    }

    public function applyProductChange(?array $before, ?array $after): void
    {
        $beforeBucket = $before === null ? null : $this->bucketOf(productRow: $before);
        $afterBucket = $after === null ? null : $this->bucketOf(productRow: $after);

        if ($beforeBucket === $afterBucket || ! $this->model->newQuery()->exists()) {
            return;
        }

        if ($beforeBucket !== null) {
            $this->model->newQuery()->where($beforeBucket)->where('product_count', '>', 0)->limit(1)->decrement('product_count');
        }

        if ($afterBucket !== null && $this->model->newQuery()->where($afterBucket)->limit(1)->increment('product_count') === 0) {
            $this->model->newQuery()->insert([...$afterBucket, 'product_count' => 1, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        }
    }

    public function isRefreshDue(): bool
    {
        $rebuiltAt = $this->model->newQuery()->min('created_at');

        return $rebuiltAt === null || Carbon::parse($rebuiltAt)->diffInSeconds(Carbon::now()) >= self::MAX_AGE_SECONDS;
    }

    public function refreshIfDue(): bool
    {
        if (! $this->isRefreshDue()) {
            return false;
        }

        $this->rebuild();

        return true;
    }

    public function rebuild(): int
    {
        $rebuiltAt = Carbon::now()->toDateTimeString();

        $groups = DB::transaction(function () use ($rebuiltAt): int {
            $this->model->newQuery()->delete();

            return DB::affectingStatement(
                'INSERT INTO product_portfolio_counts (business_module, added_by, user_id, request_status, status, product_type, is_out_of_stock, product_count, created_at, updated_at)
                 SELECT business_module, added_by, user_id, request_status, status, product_type, current_stock <= 0, COUNT(*), ?, ?
                 FROM products
                 GROUP BY business_module, added_by, user_id, request_status, status, product_type, current_stock <= 0',
                [$rebuiltAt, $rebuiltAt],
            );
        });

        return $groups;
    }

    private function bucketOf(array $productRow): array
    {
        return [
            'business_module' => $productRow['business_module'] ?? null,
            'added_by' => $productRow['added_by'] ?? null,
            'user_id' => isset($productRow['user_id']) ? (int) $productRow['user_id'] : null,
            'request_status' => (int) ($productRow['request_status'] ?? 0),
            'status' => (int) ($productRow['status'] ?? 0),
            'product_type' => $productRow['product_type'] ?? null,
            'is_out_of_stock' => isset($productRow['current_stock']) ? (int) ((float) $productRow['current_stock'] <= 0) : null,
        ];
    }
}

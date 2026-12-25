<?php

namespace Tests\Feature\Wholesale\ShopRanking;

use App\Enums\BusinessModule;
use App\Models\Shop;
use App\Services\New\ShopService as RetailShopService;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Modules\Wholesale\app\Services\ShopService;
use ReflectionClass;
use Tests\Feature\Vendor\ShopRanking\ShopRankingTestCase;
use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;

class WholesaleRankingCacheTest extends ShopRankingTestCase
{
    use RequiresWholesaleAddon;

    private const FIGURE_EXPRESSIONS = [
        'productCountExpression',
        'reviewCountExpression',
        'ratingTotalExpression',
        'positiveReviewCountExpression',
        'averageRatingExpression',
    ];

    private const HYDRATED_ATTRIBUTES = ['id', 'products_count', 'review_count', 'total_rating', 'average_rating', 'positive_review', 'orders_count', 'deepest_discount', 'is_vacation_mode_now'];

    private const PAGE_SIZE = 4;

    public function test_shop_figures_read_from_the_facet_summary_equal_the_live_product_scan(): void
    {
        $this->seedCast();

        foreach ([[ShopService::class, BusinessModule::WHOLESALE], [RetailShopService::class, BusinessModule::RETAIL]] as [$serviceClass, $module]) {
            foreach ([true, false] as $includeInHouse) {
                foreach (self::FIGURE_EXPRESSIONS as $expression) {
                    $this->assertSame(
                        $this->shopFigures(service: $this->app->make($serviceClass), expression: $expression, module: $module, includeInHouse: $includeInHouse, isSummaryRead: false),
                        $this->shopFigures(service: $this->app->make($serviceClass), expression: $expression, module: $module, includeInHouse: $includeInHouse, isSummaryRead: true),
                        "{$serviceClass}::{$expression} ({$module})",
                    );
                }
            }
        }
    }

    public function test_the_in_house_shop_figures_are_inlined_instead_of_scanned_per_shop(): void
    {
        $service = $this->app->make(ShopService::class);
        $expression = (new ReflectionClass(RetailShopService::class))->getMethod('reviewCountExpression')->invoke($service, BusinessModule::WHOLESALE, true);

        $this->assertMatchesRegularExpression('/THEN \\d+ ELSE \\(select/', $expression);
        $this->assertStringContainsString('product_category_facet_counts', $expression);
    }

    public function test_a_cached_ranking_page_hydrates_the_figures_and_previews_it_was_built_with(): void
    {
        $this->seedCast();

        foreach ($this->rankedPages() as $label => $rankedPage) {
            $built = $this->snapshot(page: $rankedPage());
            $hydrated = [];
            $queries = $this->capturedQueries(function () use (&$hydrated, $rankedPage): void {
                $hydrated = $this->snapshot(page: $rankedPage());
            });

            $this->assertNotEmpty($built, $label);
            $this->assertSame($built, $hydrated, $label);

            foreach ($queries as $sql) {
                $this->assertStringNotContainsString('product_category_facet_counts', $sql, $label);
                if (str_contains($sql, '@laravel_row')) {
                    $this->assertStringContainsString('`products`.`id` in (', $sql, $label);
                }
                $this->assertStringNotContainsString('count(*) as aggregate', $sql, $label);
            }
        }
    }

    /** @return array<string, Closure(): LengthAwarePaginator> */
    private function rankedPages(): array
    {
        $service = $this->app->make(ShopService::class);
        $everyWholesaler = [
            ShopService::FILTER_SELLER_APPROVED => true,
            ShopService::FILTER_HAS_ACTIVE_PRODUCTS_IN_MODULE => BusinessModule::WHOLESALE,
            ShopService::FILTER_INCLUDE_IN_HOUSE => true,
        ];

        return [
            'top wholesalers' => fn () => $service->getCachedTopWholesalers(dataLimit: self::PAGE_SIZE, page: 1),
            'verified sellers' => fn () => $service->getVerifiedSellers(dataLimit: self::PAGE_SIZE, page: 1),
            'top discounted' => fn () => $service->getTopDiscountedWholesalers(dataLimit: self::PAGE_SIZE, page: 1),
            'by product count' => fn () => $service->getWholesalersByProductCount(dataLimit: self::PAGE_SIZE, page: 1, relations: ['seller'], filters: $everyWholesaler),
            'directory' => fn () => $service->getWholesalerDirectory(dataLimit: self::PAGE_SIZE, page: 1, relations: ['seller'], filters: $everyWholesaler),
            'approved wholesalers' => fn () => $service->getApprovedWholesalers(dataLimit: self::PAGE_SIZE, page: 1, relations: ['seller']),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function snapshot(LengthAwarePaginator $page): array
    {
        return $page->getCollection()->map(fn (Model $shop): array => [
            ...Arr::only($shop->getAttributes(), self::HYDRATED_ATTRIBUTES),
            'total' => $page->total(),
            'preview_product_ids' => $shop->relationLoaded('products') ? $shop->products->modelKeys() : null,
            'coupon_list' => $shop->coupon_list?->modelKeys(),
        ])->all();
    }

    /** @return array<int, string> */
    private function capturedQueries(Closure $callback): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        DB::disableQueryLog();

        return array_map(fn (array $query): string => $query['query'], DB::getQueryLog());
    }

    /** @return array<int, string> */
    private function shopFigures(RetailShopService $service, string $expression, string $module, bool $includeInHouse, bool $isSummaryRead): array
    {
        $reflection = new ReflectionClass(RetailShopService::class);
        $reflection->getProperty('hasOwnerFigureSummary')->setValue($service, $isSummaryRead);

        $sql = $reflection->getMethod($expression)->invoke($service, $module, $includeInHouse);

        return Shop::query()
            ->orderBy('id')
            ->selectRaw("shops.id, {$sql} AS figure")
            ->toBase()
            ->pluck('figure', 'id')
            ->map(fn (mixed $figure): string => (string) $figure)
            ->all();
    }
}

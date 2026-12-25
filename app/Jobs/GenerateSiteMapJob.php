<?php

namespace App\Jobs;

use App\Contracts\SitemapUrlProvider;
use App\Services\New\BrandService;
use App\Services\New\BusinessPageService;
use App\Services\New\CategoryService;
use App\Services\New\ProductRetailService;
use App\Services\New\ShopService;
use App\Services\New\SiteMapService;
use Generator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\LazyCollection;
use Modules\Blog\app\Services\New\BlogService;
use Throwable;

class GenerateSiteMapJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'exports';

    public const CONNECTION = 'database_exports';

    private const UNIQUE_ID = 'sitemap';

    public int $tries = 1;

    public int $timeout = 1800;

    public int $uniqueFor = 1800;

    private const BLOG_MODULE = 'Blog';

    /** @var array<int, string> */
    private const STATIC_PAGE_ROUTES = [
        'home',
        'products',
        'categories',
        'brands',
        'vendors',
        'discounted-products',
        'contacts',
        'help-topics',
        'track-order.index',
    ];

    public function __construct(private readonly bool $publish = false)
    {
        $this->onConnection(self::CONNECTION);
        $this->onQueue(self::QUEUE);
    }

    public function uniqueId(): string
    {
        return self::UNIQUE_ID;
    }

    public function handle(
        SiteMapService $siteMapService,
        ProductRetailService $productService,
        BrandService $brandService,
        CategoryService $categoryService,
        ShopService $shopService,
        BusinessPageService $businessPageService,
        SitemapUrlProvider $moduleSitemapUrlProvider,
    ): string {
        return $siteMapService->generate(
            urls: $this->urls(
                productService: $productService,
                brandService: $brandService,
                categoryService: $categoryService,
                shopService: $shopService,
                businessPageService: $businessPageService,
                moduleSitemapUrlProvider: $moduleSitemapUrlProvider,
            ),
            publish: $this->publish,
        );
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Sitemap generation failed', ['message' => $exception->getMessage()]);
    }

    /** @return Generator<int, array{loc: string, lastmod?: mixed}> */
    private function urls(
        ProductRetailService $productService,
        BrandService $brandService,
        CategoryService $categoryService,
        ShopService $shopService,
        BusinessPageService $businessPageService,
        SitemapUrlProvider $moduleSitemapUrlProvider,
    ): Generator {
        yield from $this->staticUrls();
        yield from $this->slugUrls(rows: $productService->getIndexableSlugs(), routeName: 'product');
        yield from $this->slugUrls(rows: $brandService->getIndexableSlugs(), routeName: 'brand-products');
        yield from $this->slugUrls(rows: $categoryService->getIndexableSlugs(), routeName: 'category-products');
        yield from $this->slugUrls(rows: $shopService->getIndexableSlugs(), routeName: 'vendor-shop');
        yield from $this->slugUrls(rows: $businessPageService->getIndexableSlugs(), routeName: 'business-page.view');
        yield from $this->blogUrls();
        yield from $moduleSitemapUrlProvider->urls();
    }

    /** @return Generator<int, array{loc: string}> */
    private function staticUrls(): Generator
    {
        foreach (self::STATIC_PAGE_ROUTES as $routeName) {
            yield ['loc' => route($routeName)];
        }

        yield ['loc' => route('vendor-shop', ['slug' => getInHouseShopConfig(key: 'slug')])];
    }

    /** @return Generator<int, array{loc: string, lastmod: mixed}> */
    private function slugUrls(LazyCollection $rows, string $routeName): Generator
    {
        foreach ($rows as $row) {
            yield [
                'loc' => route($routeName, ['slug' => $row->slug]),
                'lastmod' => $row->updated_at,
            ];
        }
    }

    /** @return Generator<int, array{loc: string, lastmod: mixed}> */
    private function blogUrls(): Generator
    {
        $blogService = moduleService(moduleName: self::BLOG_MODULE, serviceClass: BlogService::class);

        if ($blogService === null) {
            return;
        }

        yield from $this->slugUrls(rows: $blogService->getIndexableSlugs(), routeName: 'frontend.blog.details');
    }
}

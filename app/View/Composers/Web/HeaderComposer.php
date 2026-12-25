<?php

namespace App\View\Composers\Web;

use App\Services\New\BrandService;
use App\Services\New\CategoryService;
use App\Services\New\Deal\FeaturedDealService;
use App\Services\New\ProductRetailService;
use App\Services\New\ShopService;
use Illuminate\View\View;

class HeaderComposer
{
    public const CATEGORY_LIMIT = 11;

    public const BRAND_LIMIT = 9;

    public const PUBLISHING_HOUSE_LIMIT = 30;

    /** @var array<string, mixed>|null */
    private ?array $resolved = null;

    public function __construct(
        private readonly CategoryService $retailCategoryService,
        private readonly BrandService $retailBrandService,
        private readonly ProductRetailService $retailProductService,
        private readonly ShopService $shopService,
        private readonly FeaturedDealService $featuredDealService,
    ) {}

    public function compose(View $view): void
    {
        $view->with($this->resolved ??= $this->build());
    }

    /** @return array<string, mixed> */
    private function build(): array
    {
        return [
            'headerCategories' => $this->retailCategoryService->getCachedHeaderList(
                limit: self::CATEGORY_LIMIT,
                productCounts: $this->retailProductService->getActiveCategoryCountResolver(),
            ),
            'headerBrands' => $this->retailBrandService->getCachedMenuList(
                limit: self::BRAND_LIMIT,
                productCounts: $this->retailProductService->getActiveBrandCountResolver(),
            ),
            'headerFeaturedDealCount' => $this->featuredDealCount(),
            'headerInHouseShop' => $this->shopService->findBy(['author_type' => ShopService::AUTHOR_TYPE_ADMIN]),
            'headerPublishingHouseLimit' => self::PUBLISHING_HOUSE_LIMIT,
            'headerPublishingHouseMoreUrl' => route('publishing-houses.header-menu'),
        ];
    }

    private function featuredDealCount(): int
    {
        $deal = $this->featuredDealService->getCachedRunningDeals()->first();

        return $deal === null ? 0 : $this->retailProductService->count([
            ProductRetailService::FILTER_ACTIVE => true,
            ProductRetailService::FILTER_FEATURED_DEAL => $deal->id,
        ]);
    }
}

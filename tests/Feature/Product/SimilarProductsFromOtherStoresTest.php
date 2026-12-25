<?php

namespace Tests\Feature\Product;

use App\Models\Product;
use App\Services\New\ProductRetailService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class SimilarProductsFromOtherStoresTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const FIXTURE_CATEGORY_ID = 987654321;

    private ProductRetailService $productService;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->pinBusinessSetting(type: 'business_mode', value: 'multi');
        Cache::flush();
        RequestMemo::flush();
        $this->productService = app(ProductRetailService::class);
    }

    public function test_an_in_house_product_excludes_every_in_house_product_but_keeps_a_vendor_sharing_its_user_id(): void
    {
        $vendorTemplate = $this->findActiveTemplate(addedBy: ProductRetailService::ADDED_BY_SELLER);
        $sharedUserId = (int) $vendorTemplate->user_id;

        $viewed = $this->replicate(template: $this->findActiveTemplate(addedBy: ProductRetailService::ADDED_BY_ADMIN), userId: $sharedUserId);
        $sameStore = $this->replicate(template: $viewed, userId: $sharedUserId);
        $otherStore = $this->replicate(template: $vendorTemplate, userId: $sharedUserId);

        $similarIds = $this->getSimilarIds(viewed: $viewed);

        $this->assertNotContains($sameStore->id, $similarIds);
        $this->assertContains($otherStore->id, $similarIds);
    }

    public function test_a_vendor_product_excludes_its_own_vendor_but_keeps_in_house_products_sharing_its_user_id(): void
    {
        $vendorTemplate = $this->findActiveTemplate(addedBy: ProductRetailService::ADDED_BY_SELLER);
        $sharedUserId = (int) $vendorTemplate->user_id;

        $viewed = $this->replicate(template: $vendorTemplate, userId: $sharedUserId);
        $sameStore = $this->replicate(template: $vendorTemplate, userId: $sharedUserId);
        $inHouse = $this->replicate(template: $this->findActiveTemplate(addedBy: ProductRetailService::ADDED_BY_ADMIN), userId: $sharedUserId);

        $similarIds = $this->getSimilarIds(viewed: $viewed);

        $this->assertNotContains($sameStore->id, $similarIds);
        $this->assertContains($inHouse->id, $similarIds);
    }

    public function test_the_list_without_the_filter_still_holds_the_same_store(): void
    {
        $vendorTemplate = $this->findActiveTemplate(addedBy: ProductRetailService::ADDED_BY_SELLER);
        $viewed = $this->replicate(template: $vendorTemplate, userId: (int) $vendorTemplate->user_id);
        $sameStore = $this->replicate(template: $vendorTemplate, userId: (int) $vendorTemplate->user_id);

        $ids = $this->productService->getLimitedActiveList(
            filters: ['category_id' => self::FIXTURE_CATEGORY_ID],
            excludeIds: [$viewed->id],
        )->pluck('id')->all();

        $this->assertContains($sameStore->id, $ids);
    }

    private function getSimilarIds(Product $viewed): array
    {
        return $this->productService->getLimitedActiveList(
            filters: [
                'category_id' => self::FIXTURE_CATEGORY_ID,
                ProductRetailService::FILTER_EXCLUDE_OWNER => ['added_by' => $viewed->added_by, 'user_id' => (int) $viewed->user_id],
            ],
            excludeIds: [$viewed->id],
        )->pluck('id')->all();
    }

    private function findActiveTemplate(string $addedBy): Product
    {
        return $this->requireFixture(
            $this->productService->getLimitedActiveList(filters: ['added_by' => $addedBy], dataLimit: 1)->first(),
            'active '.$addedBy.' product',
        );
    }

    private function replicate(Product $template, int $userId): Product
    {
        $product = $template->replicate();
        $product->forceFill([
            'user_id' => $userId,
            'category_id' => self::FIXTURE_CATEGORY_ID,
            'slug' => 'similar-other-store-'.Str::lower(Str::random(12)),
            'code' => 'SO'.random_int(100000, 999999),
        ])->save();

        return $product;
    }
}

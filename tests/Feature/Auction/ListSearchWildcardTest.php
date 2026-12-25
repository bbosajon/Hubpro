<?php

namespace Tests\Feature\Auction;

use App\Enums\BusinessModule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Auction\app\Services\New\BrandService;
use Modules\Auction\app\Services\New\CategoryService;
use Modules\Auction\app\Services\New\ProductService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class ListSearchWildcardTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const PERCENT_NAME = 'Qzwild 50% off';

    private const UNDERSCORE_NAME = 'Qzwild snake_case';

    private const PLAIN_NAME = 'Qzwild plain';

    #[Test]
    public function the_admin_auction_list_matches_percent_and_underscore_literally(): void
    {
        $this->seedAuction(['name' => self::PERCENT_NAME]);
        $this->seedAuction(['name' => self::UNDERSCORE_NAME]);
        $this->seedAuction(['name' => self::PLAIN_NAME]);

        $this->assertSame([self::PERCENT_NAME], $this->adminListNames(searchValue: '%'));
        $this->assertSame([self::UNDERSCORE_NAME], $this->adminListNames(searchValue: '_'));
    }

    #[Test]
    public function the_panel_auction_search_matches_percent_and_underscore_literally(): void
    {
        $this->seedAuction(['name' => self::PERCENT_NAME]);
        $this->seedAuction(['name' => self::UNDERSCORE_NAME]);
        $this->seedAuction(['name' => self::PLAIN_NAME]);

        $this->assertSame([self::PERCENT_NAME], $this->panelListNames(searchValue: '%'));
        $this->assertSame([self::UNDERSCORE_NAME], $this->panelListNames(searchValue: '_'));
    }

    #[Test]
    public function the_auction_brand_and_category_setup_searches_match_wildcards_literally(): void
    {
        foreach ([self::PERCENT_NAME, self::UNDERSCORE_NAME, self::PLAIN_NAME] as $name) {
            $this->insertTaxonomyRow(table: 'brands', name: $name);
            $this->insertTaxonomyRow(table: 'categories', name: $name);
        }

        $brandService = app(BrandService::class);
        $categoryService = app(CategoryService::class);

        $this->assertSame([self::PERCENT_NAME], $this->probeNames($brandService->getList(searchValue: '%', dataLimit: 'all')));
        $this->assertSame([self::UNDERSCORE_NAME], $this->probeNames($brandService->getList(searchValue: '_', dataLimit: 'all')));
        $this->assertSame([self::PERCENT_NAME], $this->probeNames($categoryService->getList(searchValue: '%', dataLimit: 'all')));
        $this->assertSame([self::UNDERSCORE_NAME], $this->probeNames($categoryService->getList(searchValue: '_', dataLimit: 'all')));
    }

    private function adminListNames(string $searchValue): array
    {
        $productService = app(ProductService::class);
        $filters = $productService->getAdminFilters(query: ['searchValue' => $searchValue], type: ProductService::OWNER_INHOUSE);
        $filters['filter_sort_by'] = '';

        return $this->probeNames($productService->getAdminPaginated(filters: $filters, perPage: 500)->getCollection());
    }

    private function panelListNames(string $searchValue): array
    {
        return $this->probeNames(app(ProductService::class)->getList(
            dataLimit: 'all',
            filters: [ProductService::FILTER_PANEL_SEARCH => $searchValue],
        ));
    }

    private function probeNames(iterable $rows): array
    {
        return collect($rows)
            ->pluck('name')
            ->filter(fn (?string $name): bool => str_starts_with((string) $name, 'Qzwild'))
            ->sort()
            ->values()
            ->all();
    }

    private function insertTaxonomyRow(string $table, string $name): void
    {
        DB::table($table)->insert([
            'business_module' => BusinessModule::AUCTION,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(6)),
            ...($table === 'categories' ? ['parent_id' => 0, 'position' => 0, 'home_status' => 1, 'priority' => 1] : ['image' => 'def.png', 'status' => 1]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

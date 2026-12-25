<?php

namespace Tests\Feature\Product\PriorityOrdering;

use App\Services\New\ProductRetailService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Feature\Concerns\PinsActiveLanguages;

#[RunTestsInSeparateProcesses]
class TranslatedSearchVisibilityTest extends PriorityOrderingTestCase
{
    use PinsActiveLanguages;

    private const TRANSLATED_ONLY_FILTERS = [
        ProductRetailService::FILTER_SEARCH => self::TRANSLATED_KEYWORD,
        ProductRetailService::FILTER_SEARCH_TRANSLATED_ONLY => true,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->activateLanguages(codes: [self::TRANSLATION_LOCALE]);
        session()->put('local', self::TRANSLATION_LOCALE);
    }

    public function test_an_inactive_product_never_surfaces_through_translated_search(): void
    {
        DB::table('products')->where('id', $this->productIds['apple'])->update(['status' => 0]);

        $labels = $this->section(ProductRetailService::SECTION_SEARCH, self::TRANSLATED_ONLY_FILTERS);

        $this->assertNotContains('apple', $labels);
        $this->assertContains('item10', $labels);
    }

    public function test_an_unapproved_product_never_surfaces_through_translated_search(): void
    {
        DB::table('products')->where('id', $this->productIds['item10'])->update(['request_status' => 0]);

        $labels = $this->section(ProductRetailService::SECTION_SEARCH, self::TRANSLATED_ONLY_FILTERS);

        $this->assertNotContains('item10', $labels);
        $this->assertContains('apple', $labels);
    }

    public function test_the_storefront_dropdown_translated_fallback_hides_an_inactive_product(): void
    {
        DB::table('products')->where('id', $this->productIds['apple'])->update(['status' => 0]);

        $labels = $this->labels($this->service()->searchForStorefront(keyword: self::TRANSLATED_KEYWORD, limit: 20));

        $this->assertNotContains('apple', $labels);
        $this->assertContains('item10', $labels);
    }

    public function test_a_translated_search_page_counts_only_visible_products(): void
    {
        DB::table('products')->where('id', $this->productIds['apple'])->update(['status' => 0]);

        $page = $this->service()->getSectionList(section: ProductRetailService::SECTION_SEARCH, filters: self::TRANSLATED_ONLY_FILTERS, dataLimit: 10, page: 1);

        $this->assertNotContains('apple', $this->labels($page));
        $this->assertSame(count($this->labels($page)), $page->total());
    }
}

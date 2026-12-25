<?php

namespace Tests\Unit\AdvancedSearch;

use App\Services\New\AdvancedSearch\AdvancedSearchService;
use PHPUnit\Framework\TestCase;

class NavigationRankingTest extends TestCase
{
    private const RETAIL = 'retail';

    private const WHOLESALE = 'wholesale';

    private const MODULE_LABELS = [self::RETAIL => 'Retail', self::WHOLESALE => 'Wholesale'];

    public function test_an_exact_title_ranks_above_a_prefix_a_word_match_a_keyword_and_a_substring(): void
    {
        $entries = [
            $this->entry(title: 'Store coupon list'),
            $this->entry(title: 'Coupon setup'),
            $this->entry(title: 'Coupon'),
            $this->entry(title: 'Promotions', keywords: ['coupon campaigns']),
            $this->entry(title: 'Setup', parentTitle: 'Coupon'),
        ];

        $titles = array_column($this->rank(entries: $entries, keyword: 'Coupon'), 'title');

        $this->assertSame(['Coupon', 'Coupon setup', 'Store coupon list', 'Setup', 'Promotions'], $titles);
    }

    public function test_a_plural_keyword_matches_a_singular_title(): void
    {
        $ranked = $this->rank(entries: [$this->entry(title: 'Category setup'), $this->entry(title: 'Brand setup')], keyword: 'categories');

        $this->assertSame(['Category setup'], array_column($ranked, 'title'));
    }

    public function test_a_singular_keyword_ranks_a_plural_title_as_an_exact_match(): void
    {
        $entries = [
            $this->entry(title: 'Category setup', owner: self::WHOLESALE),
            $this->entry(title: 'Categories', owner: self::RETAIL),
        ];

        $ranked = $this->service()->rankNavigation(entries: $entries, keyword: 'category', businessModule: self::RETAIL, moduleLabels: self::MODULE_LABELS);

        $this->assertSame(['Categories', 'Category setup'], array_column($ranked, 'title'));
    }

    public function test_a_word_hidden_inside_the_module_label_is_not_a_match(): void
    {
        $entries = [$this->entry(title: 'Create vat/tax', owner: self::WHOLESALE)];

        $this->assertSame([], $this->service()->rankNavigation(entries: $entries, keyword: 'sales tax', businessModule: self::RETAIL, moduleLabels: self::MODULE_LABELS));
    }

    public function test_plural_stripping_never_touches_a_non_latin_word(): void
    {
        $ranked = $this->rank(entries: [$this->entry(title: 'ইমেল টেমপ্লেট', englishTitle: 'Email template')], keyword: 'ইমেল টেমপ্লেট');

        $this->assertCount(1, $ranked);
        $this->assertSame(100, $ranked[0]['score']);
    }

    public function test_translated_titles_in_bengali_arabic_and_hindi_are_matched(): void
    {
        $entries = [
            $this->entry(title: 'অর্ডার তালিকা', englishTitle: 'Order list'),
            $this->entry(title: 'قائمة الطلبات', englishTitle: 'Order list'),
            $this->entry(title: 'ऑर्डर सूची', englishTitle: 'Order list'),
        ];

        $this->assertSame(['অর্ডার তালিকা'], array_column($this->rank(entries: $entries, keyword: 'অর্ডার'), 'title'));
        $this->assertSame(['قائمة الطلبات'], array_column($this->rank(entries: $entries, keyword: 'الطلبات'), 'title'));
        $this->assertSame(['ऑर्डर सूची'], array_column($this->rank(entries: $entries, keyword: 'ऑर्डर सूची'), 'title'));
        $this->assertCount(3, $this->rank(entries: $entries, keyword: 'order list'));
    }

    public function test_the_current_business_module_ranks_first_among_equal_matches(): void
    {
        $entries = [
            $this->entry(title: 'Limited stock', owner: self::WHOLESALE),
            $this->entry(title: 'Limited stock', owner: self::RETAIL),
        ];

        $owners = array_column($this->service()->rankNavigation(entries: $entries, keyword: 'limited stock', businessModule: self::RETAIL, moduleLabels: self::MODULE_LABELS), 'owner_business_module');

        $this->assertSame([self::RETAIL, self::WHOLESALE], $owners);
    }

    public function test_a_module_name_scopes_the_search_only_when_more_words_follow(): void
    {
        $moduleNames = [self::RETAIL => ['retail', 'Retail'], self::WHOLESALE => ['wholesale', 'Wholesale']];

        $this->assertSame(['keyword' => 'limited stock', 'business_module' => self::WHOLESALE], $this->service()->resolveKeywordScope(keyword: 'Wholesale  limited stock', moduleNames: $moduleNames));
        $this->assertSame(['keyword' => 'wholesale', 'business_module' => null], $this->service()->resolveKeywordScope(keyword: 'Wholesale', moduleNames: $moduleNames));
        $this->assertSame(['keyword' => 'limited wholesale stock', 'business_module' => null], $this->service()->resolveKeywordScope(keyword: 'Limited wholesale stock', moduleNames: $moduleNames));
    }

    public function test_a_keyword_shorter_than_three_characters_matches_only_word_starts(): void
    {
        $ranked = $this->rank(entries: [$this->entry(title: 'Vendor list'), $this->entry(title: 'Order list')], keyword: 'or');

        $this->assertSame(['Order list'], array_column($ranked, 'title'));
    }

    public function test_highlight_segments_mark_every_word_and_its_singular_without_changing_the_text(): void
    {
        $segments = $this->service()->getHighlightSegments(text: 'Retail › Coupon setup', keyword: 'coupons setup');

        $this->assertSame('Retail › Coupon setup', implode('', array_column($segments, 'text')));
        $this->assertSame(['Coupon', 'setup'], array_values(array_column(array_filter($segments, fn (array $segment): bool => $segment['is_match']), 'text')));
    }

    public function test_highlight_segments_handle_multibyte_titles(): void
    {
        $segments = $this->service()->getHighlightSegments(text: 'ইমেল টেমপ্লেট', keyword: 'টেমপ্লেট');

        $this->assertSame([['text' => 'ইমেল ', 'is_match' => false], ['text' => 'টেমপ্লেট', 'is_match' => true]], $segments);
    }

    private function rank(array $entries, string $keyword): array
    {
        return $this->service()->rankNavigation(entries: $entries, keyword: $keyword, businessModule: self::RETAIL, moduleLabels: self::MODULE_LABELS);
    }

    private function service(): AdvancedSearchService
    {
        return new AdvancedSearchService;
    }

    private function entry(string $title, ?string $englishTitle = null, ?string $parentTitle = null, array $keywords = [], ?string $owner = null): array
    {
        return [
            'type' => AdvancedSearchService::TYPE_MENU,
            'title' => $title,
            'english_title' => $englishTitle ?? $title,
            'parent_title' => $parentTitle,
            'english_parent_title' => $parentTitle,
            'keywords' => $keywords,
            'uri' => 'admin/'.md5($title.$owner),
            'permissions' => [],
            'visibility' => [],
            'business_module' => 'common',
            'owner_business_module' => $owner,
        ];
    }
}

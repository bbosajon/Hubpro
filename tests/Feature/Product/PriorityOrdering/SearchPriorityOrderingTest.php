<?php

namespace Tests\Feature\Product\PriorityOrdering;

use App\Services\New\ProductRetailService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Feature\Concerns\PinsActiveLanguages;

#[RunTestsInSeparateProcesses]
class SearchPriorityOrderingTest extends PriorityOrderingTestCase
{
    use PinsActiveLanguages;

    #[DataProvider('translatedSearchCases')]
    public function test_translated_search_keeps_its_current_order(string $group, array $settings, array $expected): void
    {
        $this->applySettings($settings);
        $this->activateLanguages(codes: [self::TRANSLATION_LOCALE]);

        session()->put('local', self::TRANSLATION_LOCALE);

        $actual = [
            'storefront' => $this->storefront(['data_from' => 'search', 'name' => self::TRANSLATED_KEYWORD, 'search' => self::TRANSLATED_KEYWORD]),
            'section' => $this->section(ProductRetailService::SECTION_SEARCH, [
                ProductRetailService::FILTER_SEARCH => self::TRANSLATED_KEYWORD,
                ProductRetailService::FILTER_SEARCH_TRANSLATED_ONLY => true,
            ]),
        ];

        $this->assertSame(array_keys($expected), array_keys($actual));

        foreach ($expected as $surface => $order) {
            $this->assertOrderWithTies(expected: $order, actual: $actual[$surface], surface: $surface);
        }
    }

    public static function translatedSearchCases(): array
    {
        return PriorityOrderingCases::translatedSearch();
    }
}

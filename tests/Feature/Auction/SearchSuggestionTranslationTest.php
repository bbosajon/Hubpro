<?php

namespace Tests\Feature\Auction;

use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Services\New\ProductService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\PinsActiveLanguages;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class SearchSuggestionTranslationTest extends ContractTestCase
{
    use PinsActiveLanguages;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const TRANSLATED_NAMES = ['ar' => 'ساعةقديمةنادرة', 'bn' => 'পুরোনোঘড়িনিলাম'];

    public static function locales(): array
    {
        return ['arabic' => ['ar'], 'bengali' => ['bn']];
    }

    #[Test]
    #[DataProvider('locales')]
    public function the_suggestions_find_a_live_auction_by_its_translated_name_and_show_it(string $locale): void
    {
        $auctionId = $this->seedTranslatedAuction(locale: $locale);

        $suggestions = app(ProductService::class)->getSearchSuggestions(searchValue: self::TRANSLATED_NAMES[$locale]);

        $suggestion = $suggestions->firstWhere('id', $auctionId);
        $this->assertNotNull($suggestion);
        $this->assertSame(self::TRANSLATED_NAMES[$locale], $suggestion->name);
    }

    #[Test]
    public function the_suggestions_treat_like_wildcards_in_a_translated_keyword_literally(): void
    {
        $auctionId = $this->seedTranslatedAuction(locale: 'ar');

        $suggestions = app(ProductService::class)->getSearchSuggestions(searchValue: 'ساعة%نادرة');

        $this->assertNull($suggestions->firstWhere('id', $auctionId));
    }

    private function seedTranslatedAuction(string $locale): int
    {
        $this->activateLanguages(codes: array_keys(self::TRANSLATED_NAMES));
        session()->put('local', $locale);

        $auctionId = (int) $this->seedAuction(['name' => 'Qzsuggest vintage clock '.uniqid()])->id;

        DB::table('translations')->insert([
            'translationable_type' => AuctionProduct::class,
            'translationable_id' => $auctionId,
            'locale' => $locale,
            'key' => 'name',
            'value' => self::TRANSLATED_NAMES[$locale],
        ]);

        return $auctionId;
    }
}

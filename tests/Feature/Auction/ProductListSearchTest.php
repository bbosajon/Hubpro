<?php

namespace Tests\Feature\Auction;

use Modules\Auction\app\Services\New\ProductService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class ProductListSearchTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const FIRST_WORD = 'Qzfirstprobe';

    private const SECOND_WORD = 'Qzsecondprobe';

    #[Test]
    public function a_multi_word_search_lists_only_auctions_whose_name_holds_every_word(): void
    {
        $this->seedSearchFixtures();

        $html = $this->storefrontListHtml(search: self::FIRST_WORD.' '.self::SECOND_WORD);

        $this->assertStringContainsString(self::SECOND_WORD.' reversed '.self::FIRST_WORD, $html);
        $this->assertStringContainsString(self::FIRST_WORD.' and '.self::SECOND_WORD, $html);
        $this->assertStringNotContainsString('Only first word', $html);
        $this->assertStringNotContainsString('Description only', $html);
        $this->assertStringNotContainsString('One word tag', $html);
    }

    #[Test]
    public function a_tag_lists_an_auction_only_when_it_holds_the_whole_keyword(): void
    {
        $this->seedSearchFixtures();
        $wholeKeywordTag = $this->seedAuction(['name' => 'Whole keyword tag']);
        $this->seedAuctionTag(tag: self::FIRST_WORD.' '.self::SECOND_WORD.' tag', visitCount: 0, auctionProductId: $wholeKeywordTag->id);

        $html = $this->storefrontListHtml(search: self::FIRST_WORD.' '.self::SECOND_WORD);

        $this->assertStringContainsString('Whole keyword tag', $html);
        $this->assertStringNotContainsString('One word tag', $html);
    }

    #[Test]
    public function a_multi_word_search_in_a_non_latin_script_needs_every_word_too(): void
    {
        $this->seedAuction(['name' => 'Qzscript নিলাম পণ্য']);
        $this->seedAuction(['name' => 'Qzscript নিলাম শুধু']);

        $html = $this->storefrontListHtml(search: 'পণ্য নিলাম');

        $this->assertStringContainsString('Qzscript নিলাম পণ্য', $html);
        $this->assertStringNotContainsString('Qzscript নিলাম শুধু', $html);
    }

    #[Test]
    public function the_v6_auction_list_applies_the_same_every_word_rule(): void
    {
        $this->seedSearchFixtures();

        $names = collect($this->withHeaders(['lang' => 'en'])
            ->getJson('/api/v6/auction/products?'.http_build_query(['search' => self::FIRST_WORD.' '.self::SECOND_WORD, 'limit' => 50]))
            ->assertOk()
            ->json('content.data'))->pluck('name')->all();

        $this->assertContains(self::FIRST_WORD.' and '.self::SECOND_WORD, $names);
        $this->assertNotContains('Only first word '.self::FIRST_WORD, $names);
        $this->assertNotContains('Description only', $names);
        $this->assertNotContains('One word tag', $names);
    }

    #[Test]
    public function the_panel_search_does_not_list_an_auction_whose_tag_holds_one_word(): void
    {
        $this->seedSearchFixtures();

        $names = app(ProductService::class)->getList(
            dataLimit: 50,
            filters: [ProductService::FILTER_PANEL_SEARCH => self::FIRST_WORD.' '.self::SECOND_WORD],
        )->pluck('name')->all();

        $this->assertContains(self::FIRST_WORD.' and '.self::SECOND_WORD, $names);
        $this->assertNotContains('One word tag', $names);
    }

    private function seedSearchFixtures(): void
    {
        $this->seedAuction(['name' => self::FIRST_WORD.' and '.self::SECOND_WORD]);
        $this->seedAuction(['name' => self::SECOND_WORD.' reversed '.self::FIRST_WORD]);
        $this->seedAuction(['name' => 'Only first word '.self::FIRST_WORD]);
        $this->seedAuction(['name' => 'Description only', 'details' => self::FIRST_WORD.' '.self::SECOND_WORD.' in the description']);
        $oneWordTag = $this->seedAuction(['name' => 'One word tag']);
        $this->seedAuctionTag(tag: self::FIRST_WORD, visitCount: 0, auctionProductId: $oneWordTag->id);
    }

    private function storefrontListHtml(string $search): string
    {
        return (string) $this->withSession(['local' => 'en'])
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->get(route('auction.products', ['search' => $search]))
            ->assertOk()
            ->json('html_products');
    }
}

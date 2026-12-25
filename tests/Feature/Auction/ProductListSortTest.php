<?php

namespace Tests\Feature\Auction;

use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class ProductListSortTest extends ContractTestCase
{
    use AppliesHttpViewSettings;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const SEARCH_TERM = 'Qzsortprobe';

    #[Test]
    public function a_chosen_price_sort_orders_the_search_results(): void
    {
        $this->seedAuction(['name' => self::SEARCH_TERM.' Alpha phone', 'starting_price' => 900]);
        $this->seedAuction(['name' => self::SEARCH_TERM.' Beta phone', 'starting_price' => 750]);

        $this->assertNamesInOrder(
            response: $this->listAjax(route: 'auction.products', query: ['search' => self::SEARCH_TERM, 'sort_by' => 'low_to_high']),
            names: [self::SEARCH_TERM.' Beta phone', self::SEARCH_TERM.' Alpha phone'],
        );

        $this->assertNamesInOrder(
            response: $this->listAjax(route: 'auction.products', query: ['search' => self::SEARCH_TERM, 'sort_by' => 'high_to_low']),
            names: [self::SEARCH_TERM.' Alpha phone', self::SEARCH_TERM.' Beta phone'],
        );
    }

    #[Test]
    public function the_bid_sorts_order_by_the_number_of_bids(): void
    {
        $this->seedAuction(['name' => self::SEARCH_TERM.' Product A', 'starting_price' => 100, 'current_highest_bid_amount' => 500, 'total_bids' => 25]);
        $this->seedAuction(['name' => self::SEARCH_TERM.' Product B', 'starting_price' => 100, 'current_highest_bid_amount' => 900, 'total_bids' => 10]);
        $this->seedAuction(['name' => self::SEARCH_TERM.' Product C', 'starting_price' => 100, 'current_highest_bid_amount' => 300, 'total_bids' => 40]);

        $this->assertNamesInOrder(
            response: $this->listAjax(route: 'auction.products', query: ['search' => self::SEARCH_TERM, 'sort_by' => 'highest_to_lowest']),
            names: [self::SEARCH_TERM.' Product C', self::SEARCH_TERM.' Product A', self::SEARCH_TERM.' Product B'],
        );

        $this->assertNamesInOrder(
            response: $this->listAjax(route: 'auction.products', query: ['search' => self::SEARCH_TERM, 'sort_by' => 'lowest_to_highest']),
            names: [self::SEARCH_TERM.' Product B', self::SEARCH_TERM.' Product A', self::SEARCH_TERM.' Product C'],
        );
    }

    #[Test]
    public function the_auction_price_sorts_use_the_highest_bid_or_the_starting_price_without_bids(): void
    {
        $this->seedAuction(['name' => self::SEARCH_TERM.' Product A', 'starting_price' => 100, 'current_highest_bid_amount' => 500, 'total_bids' => 25]);
        $this->seedAuction(['name' => self::SEARCH_TERM.' Product B', 'starting_price' => 100, 'current_highest_bid_amount' => 900, 'total_bids' => 10]);
        $this->seedAuction(['name' => self::SEARCH_TERM.' Product C', 'starting_price' => 100, 'current_highest_bid_amount' => 300, 'total_bids' => 40]);
        $this->seedAuction(['name' => self::SEARCH_TERM.' Product D', 'starting_price' => 700, 'current_highest_bid_amount' => 0, 'total_bids' => 0]);

        $this->assertNamesInOrder(
            response: $this->listAjax(route: 'auction.products', query: ['search' => self::SEARCH_TERM, 'sort_by' => 'high_to_low']),
            names: [self::SEARCH_TERM.' Product B', self::SEARCH_TERM.' Product D', self::SEARCH_TERM.' Product A', self::SEARCH_TERM.' Product C'],
        );

        $this->assertNamesInOrder(
            response: $this->listAjax(route: 'auction.products', query: ['search' => self::SEARCH_TERM, 'sort_by' => 'low_to_high']),
            names: [self::SEARCH_TERM.' Product C', self::SEARCH_TERM.' Product A', self::SEARCH_TERM.' Product D', self::SEARCH_TERM.' Product B'],
        );
    }

    #[Test]
    public function the_list_fragment_is_never_stored_for_back_and_forward_navigation(): void
    {
        $response = $this->listAjax(route: 'auction.products', query: ['page' => 1, 'sort_by' => 'low_to_high']);

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    #[Test]
    public function name_matches_rank_above_tag_matches_within_a_chosen_sort(): void
    {
        $tagMatch = $this->seedAuction(['name' => 'Plain tag match', 'starting_price' => 10]);
        $this->seedAuctionTag(tag: self::SEARCH_TERM.' tag', visitCount: 0, auctionProductId: $tagMatch->id);
        $this->seedAuction(['name' => self::SEARCH_TERM.' name match', 'starting_price' => 500]);

        $this->assertNamesInOrder(
            response: $this->listAjax(route: 'auction.products', query: ['search' => self::SEARCH_TERM, 'sort_by' => 'low_to_high']),
            names: [self::SEARCH_TERM.' name match', 'Plain tag match'],
        );
    }

    #[Test]
    public function the_trending_page_keeps_its_ranking_until_a_sort_is_chosen(): void
    {
        $this->seedAuction(['name' => self::SEARCH_TERM.' Popular', 'total_bids' => 900000]);
        $this->seedAuction(['name' => self::SEARCH_TERM.' Newest']);

        $this->assertNamesInOrder(
            response: $this->listAjax(route: 'auction.trending-products', query: ['search' => self::SEARCH_TERM, 'sort_by' => 'recent_created']),
            names: [self::SEARCH_TERM.' Newest', self::SEARCH_TERM.' Popular'],
        );

        $html = $this->listAjax(route: 'auction.trending-products', query: [])->json('html_products');

        $this->assertStringContainsString(self::SEARCH_TERM.' Popular', $html);
        $this->assertStringNotContainsString(self::SEARCH_TERM.' Newest', substr($html, 0, (int) strpos($html, self::SEARCH_TERM.' Popular')));
    }

    #[Test]
    public function the_sort_menu_defaults_to_the_listing_order_instead_of_posting_recent_created(): void
    {
        $this->seedAuction();
        $this->applyHttpViewSettings();

        $page = $this->withSession(['local' => 'en'])->get(route('auction.trending-products'))->assertOk()->getContent();

        $this->assertStringContainsString('<option value="" selected>', $page);
        $this->assertDoesNotMatchRegularExpression('/<option value="recent_created"\s+selected/', $page);
    }

    private function listAjax(string $route, array $query): TestResponse
    {
        return $this->withSession(['local' => 'en'])
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])
            ->get(route($route, $query))
            ->assertOk();
    }

    private function assertNamesInOrder(TestResponse $response, array $names): void
    {
        $html = (string) $response->json('html_products');
        $positions = array_map(static fn (string $name): int|false => strpos($html, $name), $names);

        foreach ($positions as $index => $position) {
            $this->assertNotFalse($position, $names[$index].' is missing from the list');
        }

        $sorted = $positions;
        sort($sorted);

        $this->assertSame($sorted, $positions, 'Expected order: '.implode(' > ', $names));
    }
}

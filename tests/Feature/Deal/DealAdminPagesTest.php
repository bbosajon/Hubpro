<?php

namespace Tests\Feature\Deal;

use App\Enums\DealType;
use App\Http\Middleware\ActivationCheckMiddleware;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class DealAdminPagesTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([ActivationCheckMiddleware::class, CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        $this->applyHttpViewSettings();
        $this->actingAs(Admin::query()->findOrFail(1), 'admin');
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_flash_deal_add_product_page_keeps_the_flash_deals_menu_item_active(): void
    {
        $dealId = $this->insertDeal(dealType: DealType::FLASH, title: 'Sidebar flash deal');

        $html = $this->get(route('admin.retail.deal.add-product', ['deal_id' => $dealId]))->assertOk()->getContent();

        $this->assertMenuItemIsActive(html: $html, href: route('admin.retail.deal.flash'));
    }

    public function test_the_featured_deal_add_product_page_keeps_the_featured_deal_menu_item_active(): void
    {
        $dealId = $this->insertDeal(dealType: DealType::FEATURED, title: 'Sidebar featured deal');

        $html = $this->get(route('admin.retail.deal.feature-add-product', ['deal_id' => $dealId]))->assertOk()->getContent();

        $this->assertMenuItemIsActive(html: $html, href: route('admin.retail.deal.feature'));
    }

    public function test_the_deal_product_picker_shows_a_fixed_size_thumbnail(): void
    {
        $dealId = $this->insertDeal(dealType: DealType::FLASH, title: 'Thumbnail flash deal');

        $html = $this->get(route('admin.retail.deal.add-product', ['deal_id' => $dealId]))->assertOk()->getContent();

        if (! str_contains($html, 'action-select-product align-items-center" data-id=')) {
            $this->markTestSkipped('No active product to list in the picker.');
        }

        $this->assertStringContainsString('<img class="avatar avatar-xl border rounded object-fit-cover"', $html);
    }

    public function test_an_empty_featured_deal_search_lists_every_featured_deal(): void
    {
        $this->insertDeal(dealType: DealType::FEATURED, title: 'Empty search featured one');
        $this->insertDeal(dealType: DealType::FEATURED, title: 'Empty search featured two');

        $response = $this->get(route('admin.retail.deal.feature', ['searchValue' => '']))->assertOk();

        $response->assertSee('Empty search featured one')->assertSee('Empty search featured two');
        $this->assertDoesNotMatchRegularExpression('/<input[^>]*name="searchValue"[^>]*\srequired[\s>]/s', $response->getContent());
    }

    private function assertMenuItemIsActive(string $html, string $href): void
    {
        $this->assertMatchesRegularExpression(
            '/<a class="v2-nav-child v2-is-on" href="'.preg_quote($href, '/').'">/',
            $html,
        );
    }

    private function insertDeal(string $dealType, string $title): int
    {
        return DB::table('flash_deals')->insertGetId([
            'title' => $title,
            'slug' => str($title)->slug().'-'.uniqid(),
            'deal_type' => $dealType,
            'status' => 0,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

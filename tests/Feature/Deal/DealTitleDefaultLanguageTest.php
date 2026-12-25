<?php

namespace Tests\Feature\Deal;

use App\Http\Middleware\ActivationCheckMiddleware;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DealTitleDefaultLanguageTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const OTHER_LANGUAGE_TITLE = 'Weekend deal';

    private string $defaultLanguage;

    private string $otherLanguage;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        Storage::fake('public');
        $this->withoutMiddleware([ActivationCheckMiddleware::class, CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        $this->defaultLanguage = getSystemDefaultLanguage();
        $this->otherLanguage = $this->defaultLanguage === 'en' ? 'bn' : 'en';
        $this->actingAs(Admin::query()->findOrFail(1), 'admin');
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_flash_deal_needs_a_title_in_the_default_language(): void
    {
        $dealsBefore = DB::table('flash_deals')->count();

        $this->post(route('admin.retail.deal.flash'), $this->flashDealPayload(defaultTitle: ''))
            ->assertSessionHasErrors('title.1');

        $this->assertSame($dealsBefore, DB::table('flash_deals')->count());
    }

    public function test_a_flash_deal_update_needs_a_title_in_the_default_language(): void
    {
        $dealId = DB::table('flash_deals')->insertGetId([
            'title' => 'Default title',
            'slug' => 'default-title-'.uniqid(),
            'deal_type' => 'flash_deal',
            'status' => 0,
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDay()->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->post(route('admin.retail.deal.update-data', ['id' => $dealId]), $this->flashDealPayload(defaultTitle: ''))
            ->assertSessionHasErrors('title.1');

        $this->assertSame('Default title', DB::table('flash_deals')->where('id', $dealId)->value('title'));
    }

    public function test_a_flash_deal_with_a_default_language_title_passes_title_validation(): void
    {
        $this->post(route('admin.retail.deal.flash'), $this->flashDealPayload(defaultTitle: 'Default language deal'))
            ->assertSessionDoesntHaveErrors(['title', 'title.0', 'title.1']);
    }

    public function test_a_deal_of_the_day_needs_a_title_in_the_default_language(): void
    {
        $product = $this->requireFixture(Product::query()->where('status', 1)->orderBy('id')->first(), 'active product');
        $dealsBefore = DB::table('deal_of_the_days')->count();

        $this->post(route('admin.retail.deal.day'), [
            'lang' => [$this->otherLanguage, $this->defaultLanguage],
            'title' => [self::OTHER_LANGUAGE_TITLE, ''],
            'product_id' => $product->id,
        ])->assertSessionHasErrors('title.1');

        $this->assertSame($dealsBefore, DB::table('deal_of_the_days')->count());
    }

    public function test_a_title_that_is_not_text_is_refused_with_a_readable_message(): void
    {
        $payload = $this->flashDealPayload(defaultTitle: 'Default language deal');
        $payload['title'][1] = ['not', 'text'];

        $this->withSession(['local' => 'en'])
            ->post(route('admin.retail.deal.flash'), $payload)
            ->assertSessionHasErrors(['title.1' => 'Title must be text']);
    }

    private function flashDealPayload(string $defaultTitle): array
    {
        return [
            'deal_type' => 'flash_deal',
            'lang' => [$this->otherLanguage, $this->defaultLanguage],
            'title' => [self::OTHER_LANGUAGE_TITLE, $defaultTitle],
            'start_date' => now()->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
            'image' => UploadedFile::fake()->image('banner.png'),
        ];
    }
}

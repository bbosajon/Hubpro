<?php

namespace Tests\Feature\Api\V6;

use App\Models\Product;
use App\Services\New\Deal\DealOfTheDayService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DealOfTheDayTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();

        DB::table('deal_of_the_days')->update(['status' => 0]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_no_running_deal_answers_200_with_null_data(): void
    {
        $this->getJson('api/v6/deal-of-the-day')
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->assertJsonPath('content.data', null);
    }

    public function test_a_running_deal_is_returned(): void
    {
        $service = app(DealOfTheDayService::class);
        $product = $this->requireFixture(Product::query()->where('status', 1)->orderBy('id')->first(), 'active product');
        $deal = $service->create(data: ['title' => ['Today deal'], 'lang' => ['en']], product: $product);
        $service->updateStatus(id: $deal->id, status: true);

        $this->getJson('api/v6/deal-of-the-day')
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->assertJsonPath('content.data.id', $deal->id);
    }

    public function test_a_running_deal_reports_the_product_discount_changed_after_the_deal_was_saved(): void
    {
        $service = app(DealOfTheDayService::class);
        $product = $this->requireFixture(Product::query()->where('status', 1)->orderBy('id')->first(), 'active product');
        $product->forceFill(['discount' => 5, 'discount_type' => 'percent'])->save();
        $deal = $service->create(data: ['title' => ['Today deal'], 'lang' => ['en']], product: $product);
        $service->updateStatus(id: $deal->id, status: true);

        $this->getJson('api/v6/deal-of-the-day')->assertJsonPath('content.data.discount', 5);

        $product->refresh()->forceFill(['discount' => 12, 'discount_type' => 'flat'])->save();

        $this->getJson('api/v6/deal-of-the-day')
            ->assertOk()
            ->assertJsonPath('content.data.id', $deal->id)
            ->assertJsonPath('content.data.discount', 12)
            ->assertJsonPath('content.data.discount_type', 'flat');
    }
}

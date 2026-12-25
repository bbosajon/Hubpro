<?php

namespace Tests\Feature\Api\V6;

use App\Models\Review;
use App\Services\Cache\AppCache;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ProductSectionReviewSummaryTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const RANKED_SECTIONS = [
        'api/v6/products/best-selling',
        'api/v6/products/top-rated',
        'api/v6/products/most-searched',
    ];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Passport::$validateKeyPermissions = false;
        Cache::flush();
        AppCache::forgetAll();
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;

        parent::tearDown();
    }

    public static function sectionEndpoints(): array
    {
        return [
            'best selling' => ['api/v6/products/best-selling'],
            'top rated' => ['api/v6/products/top-rated'],
            'most searched' => ['api/v6/products/most-searched'],
            'featured' => ['api/v6/products/featured'],
            'latest' => ['api/v6/products/latest'],
            'new arrival' => ['api/v6/products/new-arrival'],
            'home categories' => ['api/v6/categories/home'],
        ];
    }

    #[Test]
    #[DataProvider('sectionEndpoints')]
    public function a_warm_section_loads_no_review_rows(string $uri): void
    {
        $this->getJson($uri, ['lang' => 'en'])->assertOk();

        $reviewRowQueries = [];
        DB::listen(function ($query) use (&$reviewRowQueries): void {
            if (str_starts_with($query->sql, 'select * from `reviews`')) {
                $reviewRowQueries[] = $query->sql;
            }
        });

        $this->getJson($uri, ['lang' => 'en'])->assertOk();

        $this->assertSame([], $reviewRowQueries);
    }

    #[Test]
    public function a_ranked_section_counts_only_the_active_customer_reviews_it_used_to_load(): void
    {
        $checked = 0;

        foreach (self::RANKED_SECTIONS as $uri) {
            foreach ([1, 2] as $pass) {
                foreach ($this->getJson($uri, ['lang' => 'en'])->assertOk()->json('content.data') as $product) {
                    $displayedReviewCount = Review::query()->withoutGlobalScopes()
                        ->where('product_id', $product['id'])
                        ->where('status', 1)
                        ->whereNull('delivery_man_id')
                        ->count();

                    $this->assertSame($displayedReviewCount, $product['reviews_count'], $uri.' pass '.$pass.' product '.$product['id']);
                    $checked++;
                }
            }
        }

        $this->requireFixture($checked > 0 ? $checked : null, 'ordered or reviewed products');
    }
}

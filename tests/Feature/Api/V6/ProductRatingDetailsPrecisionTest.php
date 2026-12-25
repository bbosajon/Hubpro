<?php

namespace Tests\Feature\Api\V6;

use App\Models\DeliveryMan;
use App\Models\Product;
use App\Models\Review;
use App\Services\Cache\AppCache;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ProductRatingDetailsPrecisionTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private Product $product;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Passport::$validateKeyPermissions = false;
        Cache::flush();
        AppCache::forgetAll();

        $this->product = $this->requireFixture(
            Product::query()->where('status', 1)->where('request_status', 1)->orderBy('id')->first(),
            'active product',
        );

        Review::query()->where('product_id', $this->product->id)->delete();

        foreach ([5, 4, 4] as $rating) {
            Review::query()->insert([
                'product_id' => $this->product->id,
                'customer_id' => 1,
                'comment' => 'precision check',
                'rating' => $rating,
                'status' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;

        parent::tearDown();
    }

    #[Test]
    public function product_details_rating_details_average_carries_two_decimals_like_average_review(): void
    {
        $data = $this->getJson('api/v6/products/'.$this->product->slug, ['lang' => 'en'])->assertOk()->json('content.data');

        $this->assertSame('4.33', $data['average_review']);
        $this->assertSame('4.33', (string) $data['rating_details'][0]['average']);
    }

    #[Test]
    public function the_deliveryman_rating_relation_carries_two_decimals(): void
    {
        $deliveryMan = $this->requireFixture(DeliveryMan::query()->orderBy('id')->first(), 'delivery man');

        Review::query()->where('delivery_man_id', $deliveryMan->id)->delete();

        foreach ([5, 4, 4] as $rating) {
            Review::query()->insert([
                'product_id' => $this->product->id,
                'customer_id' => 1,
                'delivery_man_id' => $deliveryMan->id,
                'rating' => $rating,
                'status' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->assertSame('4.33', (string) $deliveryMan->load('rating')->rating->first()->average);
    }
}

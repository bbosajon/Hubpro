<?php

namespace Tests\Feature\Search;

use App\Enums\DealType;
use App\Services\New\CouponService;
use App\Services\New\DeliveryManService;
use App\Services\New\Deal\FeaturedDealService;
use App\Services\New\Deal\FlashDealService;
use App\Services\New\NotificationService;
use App\Services\New\OrderService;
use App\Services\New\ReviewService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class RetailListWildcardSearchTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PERCENT_VALUE = 'qzw%ild';

    private const PERCENT_DECOY = 'qzwXild';

    private const UNDERSCORE_VALUE = 'qzw_ild';

    private const UNDERSCORE_DECOY = 'qzwYild';

    private const ALL_VALUES = [self::PERCENT_VALUE, self::PERCENT_DECOY, self::UNDERSCORE_VALUE, self::UNDERSCORE_DECOY];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_the_order_list_and_its_export_match_percent_and_underscore_literally(): void
    {
        $template = (array) $this->requireFixture(DB::table('orders')->where('business_module', 'retail')->first(), 'retail order');

        foreach (self::ALL_VALUES as $transactionRef) {
            DB::table('orders')->insert([...array_diff_key($template, ['id' => null]), 'transaction_ref' => $transactionRef]);
        }

        $orderService = app(OrderService::class);

        $this->assertSame([self::PERCENT_VALUE], $this->probeValues($orderService->getList(searchValue: self::PERCENT_VALUE, dataLimit: 'all'), 'transaction_ref'));
        $this->assertSame([self::UNDERSCORE_VALUE], $this->probeValues($orderService->getList(searchValue: self::UNDERSCORE_VALUE, dataLimit: 'all'), 'transaction_ref'));
    }

    public function test_the_vendor_order_search_matches_percent_and_underscore_literally(): void
    {
        $template = (array) $this->requireFixture(
            DB::table('orders')->where('business_module', 'retail')->where('seller_is', 'seller')->first(),
            'retail vendor order',
        );

        foreach (self::ALL_VALUES as $transactionRef) {
            DB::table('orders')->insert([...array_diff_key($template, ['id' => null]), 'transaction_ref' => $transactionRef]);
        }

        $orderService = app(OrderService::class);
        $sellerId = (int) $template['seller_id'];

        $this->assertSame([self::PERCENT_VALUE], $this->probeValues($orderService->getSellerOrderList(sellerId: $sellerId, searchValue: self::PERCENT_VALUE, dataLimit: 'all'), 'transaction_ref'));
        $this->assertSame([self::UNDERSCORE_VALUE], $this->probeValues($orderService->getSellerOrderList(sellerId: $sellerId, searchValue: self::UNDERSCORE_VALUE, dataLimit: 'all'), 'transaction_ref'));
    }

    public function test_the_coupon_list_matches_percent_and_underscore_literally(): void
    {
        foreach (self::ALL_VALUES as $code) {
            DB::table('coupons')->insert([
                'business_module' => 'retail',
                'title' => $code,
                'code' => $code,
                'discount_type' => 'amount',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $couponService = app(CouponService::class);

        $this->assertSame([self::PERCENT_VALUE], $this->probeValues($couponService->getList(searchValue: self::PERCENT_VALUE, dataLimit: 'all'), 'code'));
        $this->assertSame([self::UNDERSCORE_VALUE], $this->probeValues($couponService->getList(searchValue: self::UNDERSCORE_VALUE, dataLimit: 'all'), 'code'));
    }

    public function test_the_flash_and_featured_deal_lists_match_percent_and_underscore_literally(): void
    {
        foreach ([DealType::FLASH, DealType::FEATURED] as $dealType) {
            foreach (self::ALL_VALUES as $title) {
                DB::table('flash_deals')->insert([
                    'title' => $title,
                    'deal_type' => $dealType,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        foreach ([app(FlashDealService::class), app(FeaturedDealService::class)] as $dealService) {
            $this->assertSame([self::PERCENT_VALUE], $this->probeValues($dealService->getList(searchValue: self::PERCENT_VALUE, dataLimit: 'all'), 'title'));
            $this->assertSame([self::UNDERSCORE_VALUE], $this->probeValues($dealService->getList(searchValue: self::UNDERSCORE_VALUE, dataLimit: 'all'), 'title'));
        }
    }

    public function test_the_sent_notification_list_matches_percent_and_underscore_literally(): void
    {
        foreach (self::ALL_VALUES as $title) {
            DB::table('notifications')->insert([
                'business_module' => 'retail',
                'title' => $title,
                'description' => $title,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $notificationService = app(NotificationService::class);

        $this->assertSame([self::PERCENT_VALUE], $this->probeValues($notificationService->getList(searchValue: self::PERCENT_VALUE, dataLimit: 'all'), 'title'));
        $this->assertSame([self::UNDERSCORE_VALUE], $this->probeValues($notificationService->getList(searchValue: self::UNDERSCORE_VALUE, dataLimit: 'all'), 'title'));
    }

    public function test_the_review_list_matches_percent_and_underscore_literally(): void
    {
        $template = (array) $this->requireFixture(DB::table('reviews')->first(), 'review');

        foreach (self::ALL_VALUES as $comment) {
            DB::table('reviews')->insert([...array_diff_key($template, ['id' => null]), 'comment' => $comment, 'status' => 1]);
        }

        $reviewService = app(ReviewService::class);

        $this->assertSame([self::PERCENT_VALUE], $this->probeValues($reviewService->getList(searchValue: self::PERCENT_VALUE, dataLimit: 'all', filters: [ReviewService::FILTER_INCLUDE_INACTIVE => true]), 'comment'));
        $this->assertSame([self::UNDERSCORE_VALUE], $this->probeValues($reviewService->getList(searchValue: self::UNDERSCORE_VALUE, dataLimit: 'all', filters: [ReviewService::FILTER_INCLUDE_INACTIVE => true]), 'comment'));
    }

    public function test_the_delivery_man_list_matches_percent_and_underscore_literally(): void
    {
        $template = (array) $this->requireFixture(DB::table('delivery_men')->first(), 'delivery man');

        foreach (self::ALL_VALUES as $index => $firstName) {
            DB::table('delivery_men')->insert([
                ...array_diff_key($template, ['id' => null]),
                'f_name' => $firstName,
                'l_name' => 'Probe',
                'email' => "probe{$index}@wildcard.test",
                'phone' => '0170000000'.$index,
                'full_phone' => '+880170000000'.$index,
            ]);
        }

        $deliveryManService = app(DeliveryManService::class);

        $this->assertSame([self::PERCENT_VALUE], $this->probeValues($deliveryManService->getList(searchValue: self::PERCENT_VALUE, dataLimit: 'all'), 'f_name'));
        $this->assertSame([self::UNDERSCORE_VALUE], $this->probeValues($deliveryManService->getList(searchValue: self::UNDERSCORE_VALUE, dataLimit: 'all'), 'f_name'));
    }

    private function probeValues(Collection $rows, string $column): array
    {
        return $rows->pluck($column)
            ->filter(fn (mixed $value): bool => in_array($value, self::ALL_VALUES, true))
            ->values()
            ->all();
    }
}

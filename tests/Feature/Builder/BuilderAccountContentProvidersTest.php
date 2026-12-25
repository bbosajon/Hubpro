<?php

namespace Tests\Feature\Builder;

use App\Builder\ContactProvider;
use App\Builder\InboxProvider;
use App\Builder\NewsletterProvider;
use App\Builder\PushNotificationProvider;
use App\Builder\ReviewProvider;
use App\Builder\WishlistProvider;
use App\Enums\BusinessModule;
use App\Models\Seller;
use App\Models\Shop;
use App\Models\User;
use App\Services\New\ProductService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Builder\app\Services\StorefrontContext;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class BuilderAccountContentProvidersTest extends TestCase
{
    use DatabaseTransactions;
    use PinsBusinessSettings;

    public function test_item_review_is_written_once_per_ordered_item(): void
    {
        $customer = $this->customer();
        $productId = $this->product(businessModule: BusinessModule::RETAIL);
        $orderId = $this->deliveredOrder(customerId: $customer->id, productIds: [$productId]);
        $provider = app(ReviewProvider::class);

        $context = $provider->reviewContext(scope: null, orderId: $orderId, customerId: $customer->id);
        $this->assertSame($orderId, $context['orderId']);
        $this->assertSame([$productId], array_column($context['items'], 'id'));
        $this->assertFalse($context['items'][0]['reviewed']);
        $this->assertNull($context['deliveryMan']);
        $this->assertFalse($context['allReviewed']);

        $submitted = $provider->submitItemReview(scope: null, orderId: $orderId, customerId: $customer->id, itemId: $productId, rating: 4, comment: 'Fine item');
        $this->assertTrue($submitted['success']);
        $this->assertSame($orderId.'01', $submitted['reviewId']);
        $this->assertSame(1, DB::table('reviews')->where('id', $orderId.'01')->where('product_id', $productId)->where('rating', 4)->count());

        $repeated = $provider->submitItemReview(scope: null, orderId: $orderId, customerId: $customer->id, itemId: $productId, rating: 5, comment: 'Again');
        $this->assertFalse($repeated['success']);
        $this->assertSame(translate('You have already reviewed this item') ?: 'You have already reviewed this item.', $repeated['error']);

        $foreign = $provider->submitItemReview(scope: null, orderId: $orderId, customerId: $customer->id, itemId: $productId + 1000000, rating: 5, comment: 'Other');
        $this->assertFalse($foreign['success']);

        $reviewed = $provider->reviewContext(scope: null, orderId: $orderId, customerId: $customer->id);
        $this->assertTrue($reviewed['items'][0]['reviewed']);
        $this->assertSame(4, $reviewed['items'][0]['rating']);
        $this->assertSame('Fine item', $reviewed['items'][0]['comment']);
        $this->assertSame($orderId.'01', $reviewed['items'][0]['reviewId']);
        $this->assertTrue($reviewed['allReviewed']);
    }

    public function test_delivery_man_review_follows_the_item_review_sequence(): void
    {
        $customer = $this->customer();
        $productId = $this->product(businessModule: BusinessModule::RETAIL);
        $deliveryManId = $this->deliveryMan();
        $orderId = $this->deliveredOrder(customerId: $customer->id, productIds: [$productId], deliveryManId: $deliveryManId);
        $provider = app(ReviewProvider::class);

        $this->assertTrue($provider->submitItemReview(scope: null, orderId: $orderId, customerId: $customer->id, itemId: $productId, rating: 5, comment: 'Item')['success']);

        $context = $provider->reviewContext(scope: null, orderId: $orderId, customerId: $customer->id);
        $this->assertSame($deliveryManId, $context['deliveryMan']['id']);
        $this->assertFalse($context['deliveryMan']['reviewed']);
        $this->assertSame(0, $context['deliveryMan']['ratingCount']);
        $this->assertFalse($context['allReviewed']);

        $submitted = $provider->submitDeliveryManReview(scope: null, orderId: $orderId, customerId: $customer->id, rating: 3, comment: 'On time');
        $this->assertTrue($submitted['success']);
        $this->assertSame(1, DB::table('reviews')->where('id', $orderId.'02')->where('delivery_man_id', $deliveryManId)->count());

        $repeated = $provider->submitDeliveryManReview(scope: null, orderId: $orderId, customerId: $customer->id, rating: 3, comment: 'Again');
        $this->assertFalse($repeated['success']);

        $reviewed = $provider->reviewContext(scope: null, orderId: $orderId, customerId: $customer->id);
        $this->assertTrue($reviewed['deliveryMan']['reviewed']);
        $this->assertSame(3, $reviewed['deliveryMan']['rating']);
        $this->assertSame(1, $reviewed['deliveryMan']['ratingCount']);
        $this->assertSame(3.0, $reviewed['deliveryMan']['avgRating']);
        $this->assertTrue($reviewed['allReviewed']);
    }

    public function test_review_ids_skip_an_inactive_review_already_holding_the_next_sequence(): void
    {
        $customer = $this->customer();
        $hiddenProductId = $this->product(businessModule: BusinessModule::RETAIL);
        $productId = $this->product(businessModule: BusinessModule::RETAIL);
        $deliveryManId = $this->deliveryMan();
        $orderId = $this->deliveredOrder(customerId: $customer->id, productIds: [$hiddenProductId, $productId], deliveryManId: $deliveryManId);
        DB::table('reviews')->insert([
            'id' => $orderId.'01',
            'customer_id' => $customer->id,
            'product_id' => $hiddenProductId,
            'order_id' => $orderId,
            'comment' => 'Hidden by the admin',
            'rating' => 2,
            'status' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $provider = app(ReviewProvider::class);

        $submitted = $provider->submitItemReview(scope: null, orderId: $orderId, customerId: $customer->id, itemId: $productId, rating: 5, comment: 'Visible');
        $this->assertTrue($submitted['success']);
        $this->assertSame($orderId.'02', $submitted['reviewId']);

        $this->assertTrue($provider->submitDeliveryManReview(scope: null, orderId: $orderId, customerId: $customer->id, rating: 4, comment: 'Rider')['success']);
        $this->assertSame(1, DB::table('reviews')->where('id', $orderId.'03')->where('delivery_man_id', $deliveryManId)->count());
        $this->assertSame(0, (int) DB::table('reviews')->where('id', $orderId.'01')->value('status'));
    }

    public function test_reviews_are_refused_for_an_order_that_is_not_delivered_to_the_customer(): void
    {
        $customer = $this->customer();
        $productId = $this->product(businessModule: BusinessModule::RETAIL);
        $orderId = $this->deliveredOrder(customerId: $customer->id, productIds: [$productId]);
        $provider = app(ReviewProvider::class);

        $this->assertNull($provider->reviewContext(scope: null, orderId: $orderId, customerId: $customer->id + 1));
        $this->assertFalse($provider->submitItemReview(scope: null, orderId: $orderId, customerId: $customer->id + 1, itemId: $productId, rating: 4, comment: 'No')['success']);
        $this->assertFalse($provider->submitDeliveryManReview(scope: null, orderId: $orderId, customerId: $customer->id, rating: 4, comment: 'No delivery man')['success']);
    }

    public function test_wishlist_toggle_adds_and_removes_retail_products_only(): void
    {
        $customer = $this->customer();
        $retailProductId = $this->product(businessModule: BusinessModule::RETAIL);
        $wholesaleProductId = $this->product(businessModule: BusinessModule::WHOLESALE);
        app(StorefrontContext::class)->setShopper(userId: $customer->id, guestId: null);
        $provider = app(WishlistProvider::class);

        $this->assertFalse($provider->has(itemId: $retailProductId));
        $this->assertTrue($provider->toggle(itemId: $retailProductId)['inWishlist']);
        $this->assertTrue($provider->has(itemId: $retailProductId));
        $this->assertSame(1, DB::table('wishlists')->where('customer_id', $customer->id)->where('product_id', $retailProductId)->count());

        $this->assertFalse($provider->toggle(itemId: $retailProductId)['inWishlist']);
        $this->assertFalse($provider->has(itemId: $retailProductId));
        $this->assertSame(0, DB::table('wishlists')->where('customer_id', $customer->id)->count());

        DB::table('wishlists')->insert(['customer_id' => $customer->id, 'product_id' => $wholesaleProductId, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertFalse($provider->has(itemId: $wholesaleProductId));

        $this->expectException(ValidationException::class);
        $provider->toggle(itemId: $wholesaleProductId);
    }

    public function test_inbox_message_to_a_vendor_opens_a_retail_thread(): void
    {
        if (! Schema::hasColumn('chattings', 'business_module')) {
            $this->markTestSkipped('Test database chattings table lacks the business_module column.');
        }

        $customer = $this->customer();
        $shop = $this->shop();
        $provider = app(InboxProvider::class);
        $sellerId = (int) $shop->seller_id;

        $this->assertNull($provider->conversation(customerId: $customer->id, storeId: null, conversationId: $sellerId + 1000000));
        $this->assertNull($provider->mostRecentConversationId(customerId: $customer->id, storeId: null));

        $sent = $provider->sendMessage(customerId: $customer->id, storeId: $shop->id, input: ['message' => 'Hello shop']);
        $this->assertSame(['conversationId' => $sellerId, 'status' => true], $sent);

        $row = DB::table('chattings')->where('user_id', $customer->id)->first();
        $this->assertSame(BusinessModule::RETAIL, $row->business_module);
        $this->assertSame($sellerId, (int) $row->seller_id);
        $this->assertSame($shop->id, (int) $row->shop_id);
        $this->assertNull($row->admin_id);
        $this->assertSame('seller', $row->notification_receiver);

        DB::table('chattings')->insert([
            'business_module' => BusinessModule::RETAIL,
            'user_id' => $customer->id,
            'seller_id' => $sellerId,
            'shop_id' => $shop->id,
            'message' => 'Reply',
            'sent_by_seller' => 1,
            'sent_by_customer' => 0,
            'seen_by_customer' => 0,
            'notification_receiver' => 'customer',
            'created_at' => now()->addMinute(),
        ]);

        $list = $provider->conversations(customerId: $customer->id, storeId: null);
        $this->assertSame(1, $list['total']);
        $this->assertSame($sellerId, $list['conversations'][0]['id']);
        $this->assertSame(1, $list['conversations'][0]['unread']);
        $this->assertSame('Reply', $list['conversations'][0]['lastMessage']);
        $this->assertSame($sellerId, $provider->mostRecentConversationId(customerId: $customer->id, storeId: null));

        $thread = $provider->conversation(customerId: $customer->id, storeId: null, conversationId: $sellerId);
        $this->assertSame(['Hello shop', 'Reply'], array_column($thread['messages'], 'text'));
        $this->assertSame(0, DB::table('chattings')->where('user_id', $customer->id)->where('seen_by_customer', 0)->count());
        $this->assertSame(0, $provider->conversations(customerId: $customer->id, storeId: null)['conversations'][0]['unread']);
    }

    public function test_inbox_message_to_the_admin_lands_in_the_admin_thread(): void
    {
        if (! Schema::hasColumn('chattings', 'business_module')) {
            $this->markTestSkipped('Test database chattings table lacks the business_module column.');
        }

        $customer = $this->customer();
        $provider = app(InboxProvider::class);

        $sent = $provider->sendMessage(customerId: $customer->id, storeId: null, input: ['conversationId' => 0, 'message' => 'Hello admin']);
        $this->assertSame(['conversationId' => 0, 'status' => true], $sent);

        $row = DB::table('chattings')->where('user_id', $customer->id)->first();
        $this->assertNull($row->seller_id);
        $this->assertSame(0, (int) $row->admin_id);
        $this->assertSame('admin', $row->notification_receiver);
        $this->assertSame(0, $provider->mostRecentConversationId(customerId: $customer->id, storeId: null));
        $this->assertContains(0, array_column($provider->conversations(customerId: $customer->id, storeId: null)['conversations'], 'id'));
        $this->assertArrayHasKey('error', $provider->sendMessage(customerId: $customer->id, storeId: null, input: ['conversationId' => 0, 'message' => ' ']));
    }

    public function test_newsletter_subscription_refuses_a_repeated_email(): void
    {
        $email = 'builder-newsletter-'.random_int(1000, 999999).'@example.com';
        $provider = app(NewsletterProvider::class);

        $this->assertSame(['success' => true], $provider->subscribe(email: ' '.strtoupper($email).' '));
        $this->assertSame(1, DB::table('subscriptions')->where('email', $email)->count());

        $repeated = $provider->subscribe(email: $email);
        $this->assertFalse($repeated['success']);
        $this->assertSame('exists', $repeated['errors'][0]['code']);
    }

    public function test_contact_message_is_stored_without_a_mobile_number(): void
    {
        $this->pinBusinessSetting(type: 'recaptcha', value: ['status' => 0]);
        $email = 'builder-contact-'.random_int(1000, 999999).'@example.com';

        $result = app(ContactProvider::class)->submit(payload: ['name' => 'Visitor', 'email' => $email, 'subject' => 'Question', 'message' => 'Hello']);

        $this->assertSame(['success' => true], $result);
        $row = DB::table('contacts')->where('email', $email)->first();
        $this->assertSame('Visitor', $row->name);
        $this->assertSame('', $row->mobile_number);
        $this->assertSame('Question', $row->subject);
    }

    public function test_push_token_is_stored_and_cleared_on_the_customer(): void
    {
        $customer = $this->customer();
        $provider = app(PushNotificationProvider::class);

        $provider->storeCustomerToken(customerId: $customer->id, token: 'builder-token');
        $this->assertSame('builder-token', DB::table('users')->where('id', $customer->id)->value('cm_firebase_token'));

        $provider->clearCustomerToken(customerId: $customer->id);
        $this->assertNull(DB::table('users')->where('id', $customer->id)->value('cm_firebase_token'));
    }

    private function customer(): User
    {
        return User::query()->create([
            'f_name' => 'Builder',
            'l_name' => 'Customer',
            'phone' => '0170000'.random_int(1000, 9999),
            'email' => 'builder-account-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
            'is_active' => 1,
        ]);
    }

    private function shop(): Shop
    {
        $seller = Seller::query()->create([
            'f_name' => 'Builder',
            'l_name' => 'Vendor',
            'phone' => '0160000'.random_int(1000, 9999),
            'email' => 'builder-account-vendor-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
            'status' => 'approved',
        ]);

        return Shop::query()->create([
            'seller_id' => $seller->id,
            'name' => 'Builder shop',
            'slug' => 'builder-account-shop-'.random_int(1000, 999999),
            'address' => 'Address',
            'contact' => '0160000'.random_int(1000, 9999),
            'banner' => 'def.png',
        ]);
    }

    private function product(string $businessModule): int
    {
        return DB::table('products')->insertGetId([
            'name' => 'Builder product',
            'added_by' => ProductService::ADDED_BY_SELLER,
            'user_id' => random_int(900000, 999999),
            'business_module' => $businessModule,
            'status' => 1,
            'request_status' => ProductService::REQUEST_STATUS_APPROVED,
        ]);
    }

    private function deliveryMan(): int
    {
        return DB::table('delivery_men')->insertGetId([
            'f_name' => 'Builder',
            'l_name' => 'Rider',
            'phone' => '0150000'.random_int(1000, 9999),
            'email' => 'builder-rider-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
        ]);
    }

    private function deliveredOrder(int $customerId, array $productIds, ?int $deliveryManId = null): int
    {
        $orderId = DB::table('orders')->insertGetId([
            'customer_id' => $customerId,
            'is_guest' => 0,
            'business_module' => BusinessModule::RETAIL,
            'order_status' => 'delivered',
            'delivery_man_id' => $deliveryManId,
            'order_amount' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($productIds as $productId) {
            DB::table('order_details')->insert([
                'order_id' => $orderId,
                'product_id' => $productId,
                'qty' => 1,
                'price' => 100,
                'product_details' => json_encode(['name' => 'Builder product']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $orderId;
    }
}

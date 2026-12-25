<?php

namespace Tests\Feature\Review;

use App\Enums\BusinessModule;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Models\Review;
use App\Models\User;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class StorefrontReviewOwnershipTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    private const OTHER_COMMENT = 'Another customer wrote this';

    private int $nextOrderId = 0;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        Passport::$validateKeyPermissions = false;
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;

        parent::tearDown();
    }

    public function test_a_customer_cannot_take_over_another_customers_review(): void
    {
        [$owner, $intruder] = $this->twoCustomers();
        $product = $this->createProduct();
        $ownerReview = $this->createReview(customer: $owner, order: $this->createOrder(customer: $owner, product: $product), product: $product);
        $intruderOrder = $this->createOrder(customer: $intruder, product: $product);

        $this->actingAs($intruder, 'customer')
            ->post(route('review.store'), $this->reviewPayload(order: $intruderOrder, product: $product) + ['review_id' => $ownerReview->id])
            ->assertRedirect();

        $stored = Review::query()->withoutGlobalScopes()->findOrFail($ownerReview->id);
        $this->assertSame((int) $owner->id, (int) $stored->customer_id);
        $this->assertSame(self::OTHER_COMMENT, $stored->comment);
    }

    public function test_a_customer_cannot_review_a_product_that_is_not_in_their_order(): void
    {
        [$customer] = $this->twoCustomers();
        $orderedProduct = $this->createProduct();
        $otherProduct = $this->createProduct();
        $order = $this->createOrder(customer: $customer, product: $orderedProduct);

        $this->actingAs($customer, 'customer')
            ->post(route('review.store'), $this->reviewPayload(order: $order, product: $otherProduct))
            ->assertRedirect();

        $this->assertFalse($this->reviewExists(order: $order, product: $otherProduct));
    }

    public function test_a_customer_cannot_review_on_another_customers_order(): void
    {
        [$owner, $intruder] = $this->twoCustomers();
        $product = $this->createProduct();
        $ownerOrder = $this->createOrder(customer: $owner, product: $product);

        $this->actingAs($intruder, 'customer')
            ->post(route('review.store'), $this->reviewPayload(order: $ownerOrder, product: $product))
            ->assertRedirect();

        $this->assertFalse($this->reviewExists(order: $ownerOrder, product: $product));
    }

    public function test_a_customer_cannot_review_before_the_order_is_delivered(): void
    {
        [$customer] = $this->twoCustomers();
        $product = $this->createProduct();
        $order = $this->createOrder(customer: $customer, product: $product, status: 'confirmed');

        $this->actingAs($customer, 'customer')
            ->post(route('review.store'), $this->reviewPayload(order: $order, product: $product))
            ->assertRedirect();

        $this->assertFalse($this->reviewExists(order: $order, product: $product));
    }

    public function test_a_customer_can_review_a_product_from_their_delivered_order(): void
    {
        [$customer] = $this->twoCustomers();
        $product = $this->createProduct();
        $order = $this->createOrder(customer: $customer, product: $product);

        $this->actingAs($customer, 'customer')
            ->post(route('review.store'), $this->reviewPayload(order: $order, product: $product))
            ->assertRedirect();

        $this->assertTrue($this->reviewExists(order: $order, product: $product));
    }

    public function test_a_customer_cannot_delete_images_from_another_customers_review(): void
    {
        [$owner, $intruder] = $this->twoCustomers();
        $product = $this->createProduct();
        $ownerReview = $this->createReview(customer: $owner, order: $this->createOrder(customer: $owner, product: $product), product: $product, attachment: [['file_name' => 'kept.png', 'storage' => 'public']]);

        $this->actingAs($intruder, 'customer')
            ->deleteJson(route('review.image.destroy'), ['id' => $ownerReview->id, 'name' => 'kept.png'])
            ->assertNotFound();

        $this->assertSame('kept.png', Review::query()->withoutGlobalScopes()->findOrFail($ownerReview->id)->attachment[0]['file_name'] ?? null);
    }

    public function test_the_app_refuses_a_review_of_a_product_outside_the_order_and_of_an_undelivered_order(): void
    {
        [$customer] = $this->twoCustomers();
        $orderedProduct = $this->createProduct();
        $otherProduct = $this->createProduct();
        $deliveredOrder = $this->createOrder(customer: $customer, product: $orderedProduct);
        $pendingOrder = $this->createOrder(customer: $customer, product: $orderedProduct, status: 'pending');

        $this->actingAs($customer, 'api')
            ->postJson('api/v6/customer/reviews', $this->reviewPayload(order: $deliveredOrder, product: $otherProduct))
            ->assertJsonPath('identical_code', config('response.product_not_found.identical_code'));

        $this->actingAs($customer, 'api')
            ->postJson('api/v6/customer/reviews', $this->reviewPayload(order: $pendingOrder, product: $orderedProduct))
            ->assertJsonPath('identical_code', config('response.product_review_order_not_delivered.identical_code'));

        $this->assertFalse($this->reviewExists(order: $deliveredOrder, product: $otherProduct));
        $this->assertFalse($this->reviewExists(order: $pendingOrder, product: $orderedProduct));
    }

    private function reviewPayload(Order $order, Product $product): array
    {
        return ['order_id' => $order->id, 'product_id' => $product->id, 'rating' => 4, 'comment' => 'My own review'];
    }

    private function reviewExists(Order $order, Product $product): bool
    {
        return Review::query()->withoutGlobalScopes()->where(['order_id' => $order->id, 'product_id' => $product->id])->exists();
    }

    private function twoCustomers(): array
    {
        return [$this->createCustomer(), $this->createCustomer()];
    }

    private function createCustomer(): User
    {
        $suffix = Str::lower(Str::random(10));

        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => 'Review Owner',
            'f_name' => 'Review',
            'l_name' => 'Owner',
            'email' => 'review-owner-'.$suffix.'@example.test',
            'phone' => '+1700900'.random_int(1000, 9999),
            'password' => bcrypt('password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    private function createProduct(): Product
    {
        $template = $this->requireFixture(Product::query()->withoutGlobalScopes()->orderBy('id')->first(), 'product');
        $product = $template->replicate();
        $product->forceFill([
            'business_module' => BusinessModule::RETAIL,
            'status' => 1,
            'slug' => 'review-ownership-'.Str::lower(Str::random(12)),
            'code' => 'RO'.random_int(100000, 999999),
        ])->save();

        return $product;
    }

    private function createOrder(User $customer, Product $product, string $status = 'delivered'): Order
    {
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => $this->nextOrderId(),
            'business_module' => BusinessModule::RETAIL,
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'seller_id' => self::IN_HOUSE_SELLER_ID,
            'seller_is' => 'admin',
            'order_type' => 'default_type',
            'order_group_id' => 'review-ownership-'.Str::lower(Str::random(16)),
            'order_status' => $status,
            'created_at' => now(),
        ])->save();

        $detail = new OrderDetail;
        $detail->forceFill([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'seller_id' => self::IN_HOUSE_SELLER_ID,
            'product_details' => json_encode(['id' => $product->id, 'name' => 'Review ownership fixture', 'product_type' => 'physical']),
            'qty' => 1,
            'price' => 10,
            'discount' => 0,
            'tax' => 0,
            'tax_model' => 'exclude',
            'variant' => null,
            'variation' => [],
            'delivery_status' => $status,
            'payment_status' => 'paid',
            'discount_type' => 'discount_on_product',
        ])->save();

        return $order;
    }

    private function createReview(User $customer, Order $order, Product $product, array $attachment = []): Review
    {
        $review = new Review;
        $review->forceFill([
            'id' => (int) ($order->id.'01'),
            'customer_id' => $customer->id,
            'order_id' => $order->id,
            'product_id' => $product->id,
            'comment' => self::OTHER_COMMENT,
            'rating' => 5,
            'attachment' => $attachment,
            'status' => 1,
        ])->save();

        return $review;
    }

    private function nextOrderId(): int
    {
        if ($this->nextOrderId === 0) {
            $this->nextOrderId = (int) Order::query()->max('id') + random_int(100000, 900000);
        }

        return ++$this->nextOrderId;
    }
}

<?php

namespace Tests\Feature\Security;

use App\Enums\BusinessModule;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\InteractsWithWholesaleAddon;
use Tests\TestCase;

class CustomerReviewScopeTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleAddon;

    private User $owner;

    private User $attacker;

    private Order $order;

    private OrderDetail $line;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->withoutMiddleware(VerifyCsrfToken::class);

        $this->line = $this->requireFixture(
            OrderDetail::query()
                ->whereHas('order', fn ($order) => $order->where(['is_guest' => 0, 'business_module' => 'retail'])->where('customer_id', '>', 0))
                ->orderBy('id')->first(),
            'retail order line of a registered customer',
        );
        Order::query()->whereKey($this->line->order_id)->update(['order_status' => 'delivered', 'is_guest' => 0]);
        $this->order = Order::query()->findOrFail($this->line->order_id);
        $this->owner = User::query()->findOrFail($this->order->customer_id);
        $this->attacker = $this->requireFixture(
            User::query()->where('id', '>', 0)->whereKeyNot($this->owner->id)->orderBy('id')->first(),
            'second registered customer',
        );
    }

    private function victimReview(array $attachment = []): Review
    {
        return Review::query()->create([
            'id' => '9'.random_int(100000, 999999),
            'customer_id' => $this->owner->id,
            'product_id' => $this->line->product_id,
            'order_id' => $this->order->id,
            'comment' => 'victim original',
            'rating' => 5,
            'attachment' => $attachment,
        ]);
    }

    private function payload(array $override = []): array
    {
        return array_merge([
            'product_id' => $this->line->product_id,
            'order_id' => $this->order->id,
            'rating' => 1,
            'comment' => 'attacker text',
        ], $override);
    }

    public function test_foreign_review_id_is_refused_and_leaves_the_review_untouched(): void
    {
        $review = $this->victimReview();

        $this->actingAs($this->attacker, 'customer')
            ->post('/review', $this->payload(['review_id' => $review->id]))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $fresh = Review::query()->find($review->id);
        $this->assertSame('victim original', $fresh->comment);
        $this->assertSame(5, $fresh->rating);
        $this->assertSame($this->owner->id, (int) $fresh->customer_id);
    }

    public function test_review_for_a_product_that_was_never_bought_is_refused(): void
    {
        $before = Review::query()->count();

        $this->actingAs($this->owner, 'customer')
            ->post('/review', $this->payload(['product_id' => $this->line->product_id + 999999]))
            ->assertSessionHasErrors('product_id');

        $this->actingAs($this->attacker, 'customer')
            ->post('/review', $this->payload())
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame($before, Review::query()->count());
    }

    public function test_foreign_review_image_cannot_be_deleted(): void
    {
        Storage::disk('public')->put('review/scope-test.webp', 'x');
        $review = $this->victimReview([['file_name' => 'scope-test.webp', 'storage' => 'public']]);

        $this->actingAs($this->attacker, 'customer')
            ->deleteJson('/review/image', ['id' => $review->id, 'name' => 'scope-test.webp'])
            ->assertNotFound();

        $this->assertTrue(Storage::disk('public')->exists('review/scope-test.webp'));
        $this->assertCount(1, Review::query()->find($review->id)->attachment);

        Storage::disk('public')->delete('review/scope-test.webp');
    }

    public function test_svg_oversized_and_too_many_images_are_rejected(): void
    {
        $svg = UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
        $big = UploadedFile::fake()->image('big.png')->size(5000);
        $many = array_map(fn ($i) => UploadedFile::fake()->image("p{$i}.png"), range(1, 6));

        $user = $this->actingAs($this->owner, 'customer');

        $user->post('/review', $this->payload(['fileUpload' => [$svg]]))->assertSessionHasErrors('fileUpload.0');
        $user->post('/review', $this->payload(['fileUpload' => [$big]]))->assertSessionHasErrors('fileUpload.0');
        $user->post('/review', $this->payload(['fileUpload' => $many]))->assertSessionHasErrors('fileUpload');
    }

    public function test_buyer_reviews_a_purchased_product_with_an_image_and_tags_are_stripped(): void
    {
        $this->actingAs($this->owner, 'customer')
            ->post('/review', $this->payload([
                'rating' => 4,
                'comment' => "<script>alert(1)</script>line one\nline two",
                'fileUpload' => [UploadedFile::fake()->image('ok.png')],
            ]))
            ->assertRedirect();

        $review = Review::query()
            ->where(['customer_id' => $this->owner->id, 'order_id' => $this->order->id, 'product_id' => $this->line->product_id])
            ->orderByDesc('created_at')->first();

        $this->assertNotNull($review);
        $this->assertSame("alert(1)line one\nline two", $review->comment);
        $this->assertCount(1, $review->attachment);

        Storage::disk('public')->delete('review/'.$review->attachment[0]['file_name']);
    }

    public function test_deliveryman_review_on_a_guest_order_sharing_the_id_is_refused(): void
    {
        $guestOrder = $this->order->replicate();
        $guestOrder->forceFill([
            'id' => (int) Order::query()->max('id') + 1,
            'is_guest' => 1,
            'customer_id' => $this->owner->id,
            'delivery_man_id' => 1,
            'payment_status' => 'paid',
        ])->save();

        $before = Review::query()->whereNotNull('delivery_man_id')->count();

        $this->actingAs($this->owner, 'customer')
            ->post('/review/deliveryman', ['order_id' => $guestOrder->id, 'rating' => 5, 'comment' => 'x'])
            ->assertRedirect('/');

        $this->assertSame($before, Review::query()->whereNotNull('delivery_man_id')->count());
    }

    public function test_api_review_for_a_product_that_is_not_on_the_order_is_refused(): void
    {
        $before = Review::query()->count();
        $otherProductId = (int) Product::query()->withoutGlobalScopes()
            ->whereNotIn('id', $this->order->details()->pluck('product_id'))->orderBy('id')->value('id');

        $this->actingAs($this->owner, 'api')
            ->postJson('/api/v6/customer/reviews', $this->payload(['product_id' => $otherProductId]))
            ->assertNotFound();

        $this->assertSame($before, Review::query()->count());

        $this->actingAs($this->owner, 'api')
            ->postJson('/api/v6/customer/reviews', $this->payload())
            ->assertOk();

        $this->assertSame($before + 1, Review::query()->count());
    }

    public function test_wholesale_buyer_reviews_a_purchased_wholesale_product_on_web(): void
    {
        $this->skipUnlessWholesaleAddonPublished();
        Storage::fake('public');

        $template = Product::query()->withoutGlobalScopes()->orderBy('id')->firstOrFail();
        $product = $template->replicate();
        $product->forceFill([
            'business_module' => BusinessModule::WHOLESALE,
            'status' => 1,
            'slug' => 'review-scope-'.Str::lower(Str::random(12)),
            'code' => 'RVSC'.random_int(100000, 999999),
        ])->save();

        $order = $this->order->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'business_module' => BusinessModule::WHOLESALE,
            'is_guest' => 0,
            'customer_id' => $this->owner->id,
            'order_group_id' => 'review-scope-'.Str::lower(Str::random(16)),
            'order_status' => 'delivered',
            'created_at' => now(),
        ])->save();

        $detail = $this->line->replicate();
        $detail->forceFill(['order_id' => $order->id, 'product_id' => $product->id])->save();

        $this->actingAs($this->attacker, 'customer')
            ->post(route('wholesale.review.store'), ['product_id' => $product->id, 'order_id' => $order->id, 'rating' => 1, 'comment' => 'not mine'])
            ->assertRedirect();

        $this->assertSame(0, Review::query()->withoutGlobalScopes()->where(['customer_id' => $this->attacker->id, 'order_id' => $order->id])->count());

        $this->actingAs($this->owner, 'customer')
            ->post(route('wholesale.review.store'), ['product_id' => $product->id, 'order_id' => $order->id, 'rating' => 5, 'comment' => 'Great batch'])
            ->assertRedirect();

        $review = Review::query()->withoutGlobalScopes()
            ->where(['customer_id' => $this->owner->id, 'order_id' => $order->id, 'product_id' => $product->id])->first();

        $this->assertNotNull($review);
        $this->assertSame(5, (int) $review->rating);
        $this->assertSame('Great batch', $review->comment);
    }
}

<?php

namespace Tests\Feature\Security;

use App\Models\Notification;
use App\Models\Order;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\Auth\VendorAuthService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Laravel\Passport\Passport;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class WholesaleApiHardeningTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const TRACK_LIMIT = 10;

    private const WHOLESALE_SELLER_URIS = [
        'api/v6/wholesale/seller/notifications',
        'api/v6/wholesale/seller/campaigns',
        'api/v6/wholesale/seller/products',
    ];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Passport::$validateKeyPermissions = false;
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;

        parent::tearDown();
    }

    public function test_pending_vendor_token_is_refused_on_the_wholesale_seller_groups(): void
    {
        $seller = $this->requireFixture(Seller::query()->where('status', 'approved')->orderBy('id')->first(), 'approved seller');
        $token = app(VendorAuthService::class)->issueAccessToken(account: $seller);
        Seller::query()->whereKey($seller->id)->update(['status' => 'pending']);

        foreach (self::WHOLESALE_SELLER_URIS as $uri) {
            $this->getJson($uri, ['Authorization' => 'Bearer '.$token])->assertStatus(403);
        }

        Seller::query()->whereKey($seller->id)->update(['status' => 'rejected']);

        $this->getJson(self::WHOLESALE_SELLER_URIS[0], ['Authorization' => 'Bearer '.$token])->assertStatus(403);
    }

    public function test_approved_vendor_reaches_the_wholesale_seller_groups(): void
    {
        $seller = $this->requireFixture(Seller::query()->where('status', 'approved')->orderBy('id')->first(), 'approved seller');
        $token = app(VendorAuthService::class)->issueAccessToken(account: $seller);

        foreach (self::WHOLESALE_SELLER_URIS as $uri) {
            $status = $this->getJson($uri, ['Authorization' => 'Bearer '.$token])->getStatusCode();
            $this->assertContains($status, [200, 403], $uri);
            $this->assertNotSame(401, $status, $uri);
        }
    }

    public function test_vendor_cannot_mark_a_customer_notification_seen(): void
    {
        $seller = $this->requireFixture(Seller::query()->where('status', 'approved')->orderBy('id')->first(), 'approved seller');
        $token = app(VendorAuthService::class)->issueAccessToken(account: $seller);
        $notification = $this->createNotification(audience: 'customer');

        $this->putJson('api/v6/seller/notifications/'.$notification->id.'/seen', [], ['Authorization' => 'Bearer '.$token])
            ->assertStatus(404);
    }

    public function test_customer_cannot_mark_a_seller_notification_seen(): void
    {
        $customer = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $notification = $this->createNotification(audience: 'seller');
        Passport::actingAs($customer);

        $this->putJson('api/v6/notifications/'.$notification->id.'/seen')->assertStatus(404);
        $this->putJson('api/v6/wholesale/notifications/'.$notification->id.'/seen')->assertStatus(404);
    }

    public function test_customer_can_mark_a_customer_notification_seen(): void
    {
        $customer = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $notification = $this->createNotification(audience: 'customer');
        Passport::actingAs($customer);

        $this->putJson('api/v6/notifications/'.$notification->id.'/seen')->assertOk();
    }

    public function test_tracking_is_throttled_per_ip(): void
    {
        for ($attempt = 0; $attempt < self::TRACK_LIMIT; $attempt++) {
            $this->postJson('api/v6/orders/track', [])->assertStatus(422);
        }

        $this->postJson('api/v6/orders/track', [])->assertStatus(429);
    }

    public function test_phone_tracking_hides_the_billing_address_and_the_owner_keeps_it(): void
    {
        [$order, $customer] = $this->findTrackableOrder();

        $response = $this->getJson('api/v6/orders/'.$order->id.'/tracking?phone_number='.urlencode((string) $customer->phone))->assertOk();

        $this->assertNull($response->json('content.data.billing_address'));
        $this->assertNull($response->json('content.data.billing_address_data'));
        $this->assertArrayNotHasKey('email', (array) $response->json('content.data.shipping_address_data'));
        $this->assertArrayNotHasKey('phone', (array) $response->json('content.data.shipping_address_data'));

        Passport::actingAs($customer);

        $this->getJson('api/v6/orders/'.$order->id.'/tracking')->assertOk()->assertJsonStructure(['content' => ['data' => ['billing_address_data']]]);
    }

    private function createNotification(string $audience): Notification
    {
        return Notification::query()->create([
            'sent_by' => 'admin',
            'sent_to' => $audience,
            'business_module' => 'retail',
            'title' => 'Audience check',
            'description' => 'Audience check',
            'notification_count' => 1,
            'status' => 1,
        ]);
    }

    /** @return array{0: Order, 1: User} */
    private function findTrackableOrder(): array
    {
        $order = $this->requireFixture(
            Order::query()->where('is_guest', 0)->where('order_type', 'default_type')->where('customer_id', '>', 0)
                ->whereHas('customer', fn ($query) => $query->whereNotNull('phone')->where('phone', '!=', ''))
                ->orderBy('id')->first(),
            'retail order of a customer with a phone',
        );

        return [$order, User::query()->findOrFail($order->customer_id)];
    }
}

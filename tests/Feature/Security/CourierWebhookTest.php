<?php

namespace Tests\Feature\Security;

use App\Models\Order;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Modules\Courier\app\Enums\ShipmentStatus;
use Modules\Courier\app\Events\ShipmentStatusUpdated;
use Modules\Courier\app\Models\CourierProviderSetting;
use Modules\Courier\app\Models\CourierShipment;
use Modules\Courier\app\Models\CourierWebhookLog;
use Modules\Courier\app\Providers\RouteServiceProvider;
use Modules\Courier\app\Services\New\ProviderRegistry;
use Modules\Courier\CourierProviders\LalamoveProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CourierWebhookTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PROVIDER = 'lalamove';

    private const VENDOR_A = 910001;

    private const VENDOR_B = 910002;

    private const API_KEY = 'test-api-key';

    private string $secret;

    private Order $orderA;

    private Order $orderB;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! addon_published_status('Courier')) {
            $this->markTestSkipped('Courier addon is not published.');
        }

        $this->secret = Str::random(40);

        $orders = Order::query()->orderBy('id')->limit(2)->get();
        $this->orderA = $this->requireFixture($orders->get(0), 'first order');
        $this->orderB = $this->requireFixture($orders->get(1), 'second order');

        $this->orderA->forceFill(['seller_is' => 'seller', 'seller_id' => self::VENDOR_A, 'order_status' => 'pending', 'shipping_responsibility' => 'sellerwise_shipping'])->save();
        $this->orderB->forceFill(['seller_is' => 'seller', 'seller_id' => self::VENDOR_B, 'order_status' => 'pending', 'shipping_responsibility' => 'sellerwise_shipping'])->save();

        $this->enableProvider(ownerId: self::VENDOR_A);
        $this->shipment(consignmentId: 'LL-A', order: $this->orderA, ownerId: self::VENDOR_A);
        $this->shipment(consignmentId: 'LL-B', order: $this->orderB, ownerId: self::VENDOR_B);
    }

    public function test_correctly_signed_event_updates_the_owned_order(): void
    {
        $body = $this->body(consignmentId: 'LL-A');

        $this->signedPost(body: $body)->assertOk();

        $this->assertSame('processing', $this->orderA->fresh()->order_status);
        $this->assertSame(ShipmentStatus::InTransit, CourierShipment::query()->where('consignment_id', 'LL-A')->first()->status);
    }

    public function test_unsigned_post_is_rejected_and_order_unchanged(): void
    {
        $this->postJson($this->url(), $this->body(consignmentId: 'LL-A'))->assertStatus(401);

        $this->assertSame('pending', $this->orderA->fresh()->order_status);
    }

    public function test_lalamove_registration_ping_is_acknowledged_without_logging_or_dispatching(): void
    {
        Event::fake([ShipmentStatusUpdated::class]);
        $logs = CourierWebhookLog::query()->count();

        $this->postJson($this->url(), ['ping' => 'registration'])->assertOk();

        $this->assertSame($logs, CourierWebhookLog::query()->count());
        Event::assertNotDispatched(ShipmentStatusUpdated::class);
    }

    public function test_lalamove_unsigned_body_with_an_event_is_still_rejected(): void
    {
        $this->postJson($this->url(), ['eventType' => 'ORDER_STATUS_CHANGED'])->assertStatus(401);
    }

    public function test_wrong_signature_is_rejected_and_order_unchanged(): void
    {
        $body = $this->signedBody(body: $this->body(consignmentId: 'LL-A'));
        $body['signature'] = hash_hmac('sha256', 'x', Str::random(20));

        $this->postJson($this->url(), $body)->assertStatus(401);

        $this->assertSame('pending', $this->orderA->fresh()->order_status);
    }

    public function test_disabled_provider_is_rejected(): void
    {
        CourierProviderSetting::query()->where('provider', self::PROVIDER)->update(['is_active' => false]);

        $this->signedPost(body: $this->body(consignmentId: 'LL-A'))->assertStatus(403);

        $this->assertSame('pending', $this->orderA->fresh()->order_status);
    }

    public function test_signed_webhook_cannot_change_another_vendors_order(): void
    {
        $this->signedPost(body: $this->body(consignmentId: 'LL-B'))->assertOk();
        $this->signedPost(body: $this->body(consignmentId: 'LL-A', hostOrderReference: (string) $this->orderB->id))->assertOk();

        $this->assertSame('pending', $this->orderB->fresh()->order_status);
    }

    public function test_unknown_consignment_dispatches_no_event(): void
    {
        Event::fake([ShipmentStatusUpdated::class]);

        $this->signedPost(body: $this->body(consignmentId: 'LL-NONE', hostOrderReference: (string) $this->orderA->id))->assertOk();

        Event::assertNotDispatched(ShipmentStatusUpdated::class);
    }

    public function test_mismatched_seller_blocks_the_status_change(): void
    {
        $this->orderA->forceFill(['seller_id' => self::VENDOR_B])->save();

        $this->signedPost(body: $this->body(consignmentId: 'LL-A'))->assertOk();

        $this->assertSame('pending', $this->orderA->fresh()->order_status);
    }

    public function test_log_row_redacts_secret_headers(): void
    {
        $this->signedPost(body: $this->body(consignmentId: 'LL-A'), headers: ['X-Api-Token' => 'plain-token-value'])->assertOk();

        $log = CourierWebhookLog::query()->latest('id')->first();

        $this->assertStringNotContainsString('plain-token-value', json_encode($log->headers));
        $this->assertStringNotContainsString(hash_hmac('sha256', json_encode($this->body(consignmentId: 'LL-A')), $this->secret), json_encode($log->headers));
    }

    public function test_the_webhook_route_is_throttled(): void
    {
        $route = app('router')->getRoutes()->getByName('courier.webhook');

        $this->assertContains('throttle:'.RouteServiceProvider::LIMITER_WEBHOOK, $route->gatherMiddleware());
    }

    public function test_wrong_api_key_is_rejected(): void
    {
        $this->postJson($this->url(), $this->signedBody(body: $this->body(consignmentId: 'LL-A'), apiKey: 'other-key'))->assertStatus(401);

        $this->assertSame('pending', $this->orderA->fresh()->order_status);
    }

    public function test_body_tampered_after_signing_is_rejected(): void
    {
        $body = $this->signedBody(body: $this->body(consignmentId: 'LL-B', hostOrderReference: (string) $this->orderA->id));
        $body['data']['order']['orderId'] = 'LL-A';

        $this->postJson($this->url(), $body)->assertStatus(401);

        $this->assertSame('pending', $this->orderA->fresh()->order_status);
    }

    public function test_inhouse_shipped_vendor_order_updates_through_the_platform_shipment(): void
    {
        $this->orderB->forceFill(['seller_is' => 'seller', 'seller_id' => self::VENDOR_B, 'shipping_responsibility' => 'inhouse_shipping'])->save();
        CourierShipment::query()->where('consignment_id', 'LL-B')->delete();
        $this->platformShipment(consignmentId: 'LL-P', order: $this->orderB);

        $this->postJson($this->platformUrl(), $this->signedBody(body: $this->body(consignmentId: 'LL-P', hostOrderReference: (string) $this->orderB->id), path: $this->platformUrl()))->assertOk();

        $this->assertSame('processing', $this->orderB->fresh()->order_status);
    }

    public function test_platform_shipment_cannot_move_a_sellerwise_vendor_order(): void
    {
        $this->orderB->forceFill(['seller_is' => 'seller', 'seller_id' => self::VENDOR_B, 'shipping_responsibility' => 'sellerwise_shipping'])->save();
        CourierShipment::query()->where('consignment_id', 'LL-B')->delete();
        $this->platformShipment(consignmentId: 'LL-P', order: $this->orderB);

        $this->postJson($this->platformUrl(), $this->signedBody(body: $this->body(consignmentId: 'LL-P', hostOrderReference: (string) $this->orderB->id), path: $this->platformUrl()))->assertOk();

        $this->assertSame('pending', $this->orderB->fresh()->order_status);
    }

    public function test_vendor_shipment_on_an_inhouse_order_changes_nothing(): void
    {
        $this->orderA->forceFill(['shipping_responsibility' => 'inhouse_shipping'])->save();

        $this->signedPost(body: $this->body(consignmentId: 'LL-A'))->assertOk();

        $this->assertSame('pending', $this->orderA->fresh()->order_status);
    }

    public function test_delhivery_without_a_webhook_token_is_rejected(): void
    {
        $this->assertRejectedWithoutToken(provider: 'delhivery', header: 'Authorization');
    }

    public function test_shiprocket_without_a_webhook_token_is_rejected(): void
    {
        $this->assertRejectedWithoutToken(provider: 'shiprocket', header: 'x-api-key');
    }

    private function assertRejectedWithoutToken(string $provider, string $header): void
    {
        $registry = app(ProviderRegistry::class);
        $credentials = [];

        foreach ($registry->driver($provider)->credentialFields() as $field) {
            if (! empty($field['required'])) {
                $credentials[$field['key']] = 'value';
            }
        }

        CourierProviderSetting::query()->create([
            'owner_type' => 'vendor',
            'owner_id' => self::VENDOR_A,
            'business_module' => 'retail',
            'provider' => $provider,
            'is_active' => true,
            'credentials' => $credentials,
            'settings' => [],
        ]);

        CourierShipment::query()->create([
            'owner_type' => 'vendor',
            'owner_id' => self::VENDOR_A,
            'business_module' => 'retail',
            'provider' => $provider,
            'consignment_id' => 'NT-1',
            'host_order_reference' => (string) $this->orderA->id,
            'status' => ShipmentStatus::Pending,
        ]);

        $payload = ['waybill' => 'NT-1', 'order' => (string) $this->orderA->id, 'current_status' => 'DELIVERED', 'status' => 'Delivered', 'status_type' => 'DL', 'Shipment' => ['AWB' => 'NT-1', 'ReferenceNo' => (string) $this->orderA->id, 'Status' => ['StatusType' => 'DL', 'Status' => 'Delivered']]];

        foreach ([[], [$header => ''], [$header => 'guess']] as $headers) {
            $this->postJson('/courier/webhook/'.$provider.'/vendor-'.self::VENDOR_A, $payload, $headers)->assertStatus(401);
        }

        $this->assertSame('pending', $this->orderA->fresh()->order_status);
    }

    private function url(): string
    {
        return '/courier/webhook/'.self::PROVIDER.'/vendor-'.self::VENDOR_A;
    }

    private function body(string $consignmentId, ?string $hostOrderReference = null): array
    {
        return [
            'eventType' => 'ORDER_STATUS_CHANGED',
            'data' => ['order' => [
                'orderId' => $consignmentId,
                'status' => 'ON_GOING',
                'metadata' => ['hostOrderReference' => $hostOrderReference ?? (string) $this->orderA->id],
            ]],
        ];
    }

    private function platformUrl(): string
    {
        return '/courier/webhook/'.self::PROVIDER;
    }

    private function signedBody(array $body, ?string $timestamp = null, string $apiKey = self::API_KEY, ?string $path = null): array
    {
        $timestamp ??= (string) (int) round(microtime(true) * 1000);
        $data = json_encode($body['data'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $body + [
            'apiKey' => $apiKey,
            'timestamp' => $timestamp,
            'signature' => hash_hmac('sha256', $timestamp."\r\nPOST\r\n".($path ?? $this->url())."\r\n\r\n".$data, $this->secret),
        ];
    }

    private function signedPost(array $body, array $headers = [])
    {
        return $this->postJson($this->url(), $this->signedBody(body: $body), $headers);
    }

    private function platformShipment(string $consignmentId, Order $order): void
    {
        CourierProviderSetting::query()->updateOrCreate(
            ['owner_type' => 'platform', 'owner_id' => 0, 'business_module' => 'retail', 'provider' => self::PROVIDER],
            ['is_active' => true, 'credentials' => $this->credentials(), 'settings' => []],
        );

        CourierShipment::query()->create([
            'owner_type' => 'platform',
            'owner_id' => 0,
            'business_module' => 'retail',
            'provider' => self::PROVIDER,
            'consignment_id' => $consignmentId,
            'host_order_reference' => (string) $order->id,
            'status' => ShipmentStatus::Pending,
        ]);
    }

    private function credentials(): array
    {
        $credentials = [];

        foreach ((new LalamoveProvider)->credentialFields() as $field) {
            if (! empty($field['required'])) {
                $credentials[$field['key']] = 'value';
            }
        }

        return array_merge($credentials, ['api_key' => self::API_KEY, 'api_secret' => $this->secret]);
    }

    private function enableProvider(int $ownerId): void
    {
        CourierProviderSetting::query()->create([
            'owner_type' => 'vendor',
            'owner_id' => $ownerId,
            'business_module' => 'retail',
            'provider' => self::PROVIDER,
            'is_active' => true,
            'credentials' => $this->credentials(),
            'settings' => [],
        ]);
    }

    private function shipment(string $consignmentId, Order $order, int $ownerId): void
    {
        CourierShipment::query()->create([
            'owner_type' => 'vendor',
            'owner_id' => $ownerId,
            'business_module' => 'retail',
            'provider' => self::PROVIDER,
            'consignment_id' => $consignmentId,
            'host_order_reference' => (string) $order->id,
            'status' => ShipmentStatus::Pending,
        ]);
    }
}

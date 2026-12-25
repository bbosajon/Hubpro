<?php

namespace Modules\Courier\Tests\Unit;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Modules\Courier\app\Enums\ShipmentStatus;
use Modules\Courier\app\Events\ShipmentStatusUpdated;
use Modules\Courier\app\Models\CourierShipment;
use Modules\Courier\app\Providers\RouteServiceProvider;
use Modules\Courier\app\ValueObjects\CourierOwner;
use Modules\Courier\Tests\Concerns\CourierWebhookFixtures;
use Modules\Courier\Tests\CourierTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
class WebhookAuthenticationTest extends CourierTestCase
{
    use CourierWebhookFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rebuildCourierTables();

        Http::preventStrayRequests();
        Http::fake();
        Event::fake([ShipmentStatusUpdated::class]);
    }

    public static function tokenProviders(): array
    {
        return [
            'pathao' => ['pathao', 'webhook_secret'],
            'redx' => ['redx', 'webhook_token'],
            'delhivery' => ['delhivery', 'webhook_token'],
            'shiprocket' => ['shiprocket', 'webhook_token'],
        ];
    }

    #[DataProvider('tokenProviders')]
    public function test_a_webhook_without_the_token_is_refused_and_changes_nothing(string $provider, string $credentialKey): void
    {
        $this->configure($provider, [$credentialKey => self::SECRET]);
        $shipment = $this->recordShipment($provider);

        $this->sendTokenWebhook($provider, token: null)->assertUnauthorized();

        $this->assertNothingApplied($shipment);
    }

    #[DataProvider('tokenProviders')]
    public function test_a_webhook_with_a_wrong_token_is_refused_and_changes_nothing(string $provider, string $credentialKey): void
    {
        $this->configure($provider, [$credentialKey => self::SECRET]);
        $shipment = $this->recordShipment($provider);

        $this->sendTokenWebhook($provider, token: 'guessed-secret')->assertUnauthorized();

        $this->assertNothingApplied($shipment);
    }

    #[DataProvider('tokenProviders')]
    public function test_a_blank_configured_token_refuses_every_webhook(string $provider, string $credentialKey): void
    {
        $this->configure($provider, [$credentialKey => '']);
        $shipment = $this->recordShipment($provider);

        $this->sendTokenWebhook($provider, token: null)->assertUnauthorized();
        $this->sendTokenWebhook($provider, token: '')->assertUnauthorized();

        $this->assertNothingApplied($shipment);
    }

    #[DataProvider('tokenProviders')]
    public function test_a_provider_with_no_configuration_refuses_every_webhook(string $provider, string $credentialKey): void
    {
        $shipment = $this->recordShipment($provider);

        $this->sendTokenWebhook($provider, token: null)->assertForbidden();

        $this->assertNothingApplied($shipment);
    }

    #[DataProvider('tokenProviders')]
    public function test_a_valid_webhook_moves_its_own_shipment_once_even_when_replayed(string $provider, string $credentialKey): void
    {
        $this->configure($provider, [$credentialKey => self::SECRET]);
        $shipment = $this->recordShipment($provider);

        $this->sendTokenWebhook($provider, token: self::SECRET)->assertSuccessful();
        $this->sendTokenWebhook($provider, token: self::SECRET)->assertSuccessful();

        $this->assertSame(ShipmentStatus::Delivered, $shipment->fresh()->status);
        $this->assertSame(1, $shipment->trackingEvents()->count());
        Event::assertDispatchedTimes(ShipmentStatusUpdated::class, 1);
        Event::assertDispatched(ShipmentStatusUpdated::class, fn (ShipmentStatusUpdated $event): bool => $event->hostOrderReference === self::ORDER
            && $event->consignmentId === self::CONSIGNMENT
            && $event->status === ShipmentStatus::Delivered);
    }

    #[DataProvider('tokenProviders')]
    public function test_a_valid_webhook_for_an_unknown_consignment_dispatches_nothing(string $provider, string $credentialKey): void
    {
        $this->configure($provider, [$credentialKey => self::SECRET]);
        $shipment = $this->recordShipment($provider);

        $this->sendTokenWebhook($provider, token: self::SECRET, consignment: 'CN-NEVER-BOOKED')->assertSuccessful();

        $this->assertNothingApplied($shipment);
    }

    public function test_a_valid_webhook_naming_another_providers_consignment_dispatches_nothing(): void
    {
        $this->configure('pathao', ['webhook_secret' => self::SECRET]);
        $redxShipment = $this->recordShipment('redx');

        $this->sendTokenWebhook('pathao', token: self::SECRET)->assertSuccessful();

        $this->assertNothingApplied($redxShipment);
    }

    public function test_a_valid_webhook_on_one_owners_url_does_not_reach_another_owners_shipment(): void
    {
        $this->configure('redx', ['webhook_token' => self::SECRET]);
        $vendorShipment = $this->recordShipment('redx', owner: CourierOwner::vendor(self::VENDOR_ID));

        $this->sendTokenWebhook('redx', token: self::SECRET)->assertSuccessful();

        $this->assertNothingApplied($vendorShipment);
    }

    public function test_the_order_moved_is_the_shipments_own_never_the_one_the_payload_names(): void
    {
        $this->configure('shiprocket', ['webhook_token' => self::SECRET]);
        $shipment = $this->recordShipment('shiprocket');

        $this->sendTokenWebhook('shiprocket', token: self::SECRET, hostOrderReference: self::OTHER_ORDER)->assertSuccessful();

        $this->assertSame(ShipmentStatus::Delivered, $shipment->fresh()->status);
        Event::assertDispatched(ShipmentStatusUpdated::class, fn (ShipmentStatusUpdated $event): bool => $event->hostOrderReference === self::ORDER);
        Event::assertNotDispatched(ShipmentStatusUpdated::class, fn (ShipmentStatusUpdated $event): bool => $event->hostOrderReference === self::OTHER_ORDER);
    }

    public function test_a_payload_naming_only_an_order_and_no_shipment_dispatches_nothing(): void
    {
        $this->configure('shiprocket', ['webhook_token' => self::SECRET]);
        $shipment = $this->recordShipment('shiprocket');

        $this->sendTokenWebhook('shiprocket', token: self::SECRET, consignment: '', hostOrderReference: self::ORDER)->assertSuccessful();

        $this->assertNothingApplied($shipment);
    }

    public function test_a_late_event_never_moves_a_delivered_shipment_backwards(): void
    {
        $this->configure('redx', ['webhook_token' => self::SECRET]);
        $shipment = $this->recordShipment('redx');

        $this->sendTokenWebhook('redx', token: self::SECRET)->assertSuccessful();
        $this->postWebhook('redx', ['tracking_number' => self::CONSIGNMENT, 'status' => 'agent-area-change'], query: ['token' => self::SECRET])->assertSuccessful();

        $this->assertSame(ShipmentStatus::Delivered, $shipment->fresh()->status);
        $this->assertSame(1, $shipment->trackingEvents()->count());
        Event::assertDispatchedTimes(ShipmentStatusUpdated::class, 1);
    }

    public function test_an_event_locks_the_shipment_row_before_it_records_the_tracking_row(): void
    {
        $this->configure('redx', ['webhook_token' => self::SECRET]);
        $this->recordShipment('redx');

        $statements = [];
        DB::listen(function (QueryExecuted $query) use (&$statements): void {
            $statements[] = strtolower($query->sql);
        });

        $this->sendTokenWebhook('redx', token: self::SECRET)->assertSuccessful();

        $shipmentLock = $this->firstStatementIndex(statements: $statements, needles: ['courier_shipments', 'for update']);
        $trackingInsert = $this->firstStatementIndex(statements: $statements, needles: ['insert into `courier_tracking_events`']);

        $this->assertNotNull($shipmentLock, 'The shipment row was never locked.');
        $this->assertNotNull($trackingInsert, 'No tracking row was recorded.');
        $this->assertLessThan($trackingInsert, $shipmentLock);
    }

    public function test_a_status_the_carrier_did_not_map_leaves_the_shipment_and_order_alone(): void
    {
        $this->configure('redx', ['webhook_token' => self::SECRET]);
        $shipment = $this->recordShipment('redx');

        $this->postWebhook('redx', ['tracking_number' => self::CONSIGNMENT, 'status' => 'something-new'], query: ['token' => self::SECRET])->assertSuccessful();

        $this->assertSame(ShipmentStatus::Pending, $shipment->fresh()->status);
        Event::assertNotDispatched(ShipmentStatusUpdated::class);
    }

    public function test_an_unsigned_lalamove_webhook_is_refused(): void
    {
        $this->configureLalamove();
        $shipment = $this->recordShipment('lalamove');
        $payload = $this->lalamovePayload();
        unset($payload['signature']);

        $this->postWebhook('lalamove', $payload)->assertUnauthorized();

        $this->assertNothingApplied($shipment);
    }

    public function test_a_lalamove_webhook_signed_with_another_secret_is_refused(): void
    {
        $this->configureLalamove();
        $shipment = $this->recordShipment('lalamove');

        $this->postWebhook('lalamove', $this->lalamovePayload(secret: 'attacker-secret'))->assertUnauthorized();

        $this->assertNothingApplied($shipment);
    }

    public function test_a_lalamove_webhook_whose_body_was_altered_after_signing_is_refused(): void
    {
        $this->configureLalamove();
        $shipment = $this->recordShipment('lalamove');
        $payload = $this->lalamovePayload(status: 'ASSIGNING_DRIVER');
        $payload['data']['order']['status'] = 'COMPLETED';

        $this->postWebhook('lalamove', $payload)->assertUnauthorized();

        $this->assertNothingApplied($shipment);
    }

    public function test_a_lalamove_webhook_carrying_another_accounts_api_key_is_refused(): void
    {
        $this->configureLalamove();
        $shipment = $this->recordShipment('lalamove');

        $this->postWebhook('lalamove', $this->lalamovePayload(apiKey: 'pk_test_someone_else'))->assertUnauthorized();

        $this->assertNothingApplied($shipment);
    }

    public function test_a_lalamove_webhook_is_refused_while_the_api_secret_is_blank(): void
    {
        $this->configure('lalamove', ['api_key' => self::LALAMOVE_API_KEY, 'api_secret' => '']);
        $shipment = $this->recordShipment('lalamove');

        $this->postWebhook('lalamove', $this->lalamovePayload(secret: ''))->assertForbidden();

        $this->assertNothingApplied($shipment);
    }

    public function test_a_lalamove_webhook_forged_for_another_orders_id_is_refused(): void
    {
        $this->configureLalamove();
        $shipment = $this->recordShipment('lalamove');
        $payload = $this->lalamovePayload();
        $payload['data']['order']['metadata'] = ['hostOrderReference' => self::OTHER_ORDER];

        $this->postWebhook('lalamove', $payload)->assertUnauthorized();

        $this->assertNothingApplied($shipment);
    }

    public function test_a_signed_lalamove_webhook_moves_only_the_shipments_own_order(): void
    {
        $this->configureLalamove();
        $shipment = $this->recordShipment('lalamove');

        $this->postWebhook('lalamove', $this->lalamovePayload(hostOrderReference: self::OTHER_ORDER))->assertOk();
        $this->postWebhook('lalamove', $this->lalamovePayload(hostOrderReference: self::OTHER_ORDER))->assertOk();

        $this->assertSame(ShipmentStatus::Delivered, $shipment->fresh()->status);
        Event::assertDispatchedTimes(ShipmentStatusUpdated::class, 1);
        Event::assertDispatched(ShipmentStatusUpdated::class, fn (ShipmentStatusUpdated $event): bool => $event->hostOrderReference === self::ORDER);
    }

    public function test_a_signed_lalamove_webhook_on_a_vendor_url_is_verified_against_that_url_path(): void
    {
        $vendor = CourierOwner::vendor(self::VENDOR_ID);
        $this->configureLalamove(owner: $vendor);
        $shipment = $this->recordShipment('lalamove', owner: $vendor);
        $path = '/courier/webhook/lalamove/'.$vendor->routeKey();

        $this->postWebhook('lalamove', $this->lalamovePayload(path: '/courier/webhook/lalamove'), owner: $vendor)->assertUnauthorized();
        $this->assertNothingApplied($shipment);

        $this->postWebhook('lalamove', $this->lalamovePayload(path: $path), owner: $vendor)->assertOk();
        $this->assertSame(ShipmentStatus::Delivered, $shipment->fresh()->status);
    }

    public function test_lalamoves_empty_connection_check_is_acknowledged_without_any_change(): void
    {
        $this->configureLalamove();
        $shipment = $this->recordShipment('lalamove');

        $this->call('POST', '/courier/webhook/lalamove', ['data' => ['order' => ['orderId' => self::CONSIGNMENT, 'status' => 'COMPLETED']]], [], [], ['CONTENT_TYPE' => 'application/json'], '')
            ->assertOk();

        $this->assertNothingApplied($shipment);
    }

    public function test_the_webhook_route_carries_the_named_rate_limiter(): void
    {
        $route = Route::getRoutes()->getByName('courier.webhook');

        $this->assertNotNull($route);
        $this->assertContains('throttle:'.RouteServiceProvider::LIMITER_WEBHOOK, $route->gatherMiddleware());
        $this->assertNotNull(RateLimiter::limiter(RouteServiceProvider::LIMITER_WEBHOOK));
        $this->assertNotContains('web', $route->gatherMiddleware());
    }

    private function firstStatementIndex(array $statements, array $needles): ?int
    {
        foreach ($statements as $index => $statement) {
            if (array_filter($needles, fn (string $needle): bool => ! str_contains($statement, $needle)) === []) {
                return $index;
            }
        }

        return null;
    }

    private function assertNothingApplied(CourierShipment $shipment): void
    {
        $this->assertSame(ShipmentStatus::Pending, $shipment->fresh()->status);
        $this->assertSame(0, $shipment->trackingEvents()->count());
        Event::assertNotDispatched(ShipmentStatusUpdated::class);
    }
}

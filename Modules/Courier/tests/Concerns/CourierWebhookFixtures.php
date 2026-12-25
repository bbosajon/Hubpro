<?php

namespace Modules\Courier\Tests\Concerns;

use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Modules\Courier\CourierProviders\CourierProvider;
use Modules\Courier\CourierProviders\DelhiveryProvider;
use Modules\Courier\CourierProviders\LalamoveProvider;
use Modules\Courier\CourierProviders\PathaoProvider;
use Modules\Courier\CourierProviders\RedxProvider;
use Modules\Courier\CourierProviders\ShiprocketProvider;
use Modules\Courier\app\Enums\ShipmentStatus;
use Modules\Courier\app\Models\CourierProviderSetting;
use Modules\Courier\app\Models\CourierShipment;
use Modules\Courier\app\Services\New\ProviderRegistry;
use Modules\Courier\app\ValueObjects\CourierOwner;
use Tests\Feature\Concerns\RunsMigrationSteps;

trait CourierWebhookFixtures
{
    use RunsMigrationSteps;

    private const ORDER = '7001';

    private const OTHER_ORDER = '7002';

    private const CONSIGNMENT = 'CN-7001';

    private const SECRET = 'carrier-shared-secret';

    private const LALAMOVE_API_KEY = 'pk_test_webhook';

    private const LALAMOVE_API_SECRET = 'sk_test_webhook';

    private const VENDOR_ID = 12;

    private const COURIER_TABLES = ['courier_provider_settings', 'courier_tracking_events', 'courier_shipments', 'courier_webhook_logs'];

    private const COURIER_TABLE_MIGRATIONS = [
        '2026_07_19_100001_create_courier_provider_settings_table',
        '2026_07_19_100002_create_courier_shipments_table',
        '2026_07_19_100003_create_courier_tracking_events_table',
        '2026_07_19_100004_create_courier_webhook_logs_table',
        '2026_07_29_100006_add_owner_to_courier_provider_settings_table',
        '2026_07_29_100007_add_owner_to_courier_shipments_table',
        '2026_08_08_100009_add_supersede_and_dispatch_details_to_courier_shipments_table',
        '2026_08_10_100010_scope_courier_shipment_consignment_uniqueness',
        '2026_09_17_100011_add_business_module_to_courier_provider_settings_table',
        '2026_09_17_100013_add_business_module_to_courier_shipments_table',
    ];

    private function rebuildCourierTables(): void
    {
        foreach (self::COURIER_TABLES as $table) {
            Schema::dropIfExists($table);
        }

        foreach (self::COURIER_TABLE_MIGRATIONS as $migration) {
            $this->runCourierMigration($migration);
        }

        $this->runCourierUpdateStep(step: 'addManualCancelRequiredAt');

        config(['courier.providers' => [
            'pathao' => PathaoProvider::class,
            'redx' => RedxProvider::class,
            'delhivery' => DelhiveryProvider::class,
            'shiprocket' => ShiprocketProvider::class,
            'lalamove' => LalamoveProvider::class,
        ]]);
    }

    private function runCourierMigration(string $migration): void
    {
        (require base_path("Modules/Courier/database/migrations/{$migration}.php"))->up();
    }

    private function runCourierUpdateStep(string $step): void
    {
        $this->runMigrationStep(migrationPath: 'Modules/Courier/database/migrations/2026_08_10_100100_update_courier_tables.php', step: $step);
    }

    private function sendTokenWebhook(string $provider, ?string $token, string $consignment = self::CONSIGNMENT, ?string $hostOrderReference = null): TestResponse
    {
        $hostOrderReference ??= self::OTHER_ORDER;

        return match ($provider) {
            'pathao' => $this->postWebhook($provider, [
                'consignment_id' => $consignment,
                'merchant_order_id' => $hostOrderReference,
                'order_status' => 'delivered',
            ], headers: $token === null ? [] : ['X-PATHAO-Signature' => $token]),
            'redx' => $this->postWebhook($provider, [
                'tracking_number' => $consignment,
                'invoice_number' => $hostOrderReference,
                'status' => 'delivered',
            ], query: $token === null ? [] : ['token' => $token]),
            'delhivery' => $this->postWebhook($provider, [
                'Shipment' => ['AWB' => $consignment, 'ReferenceNo' => $hostOrderReference, 'Status' => ['StatusType' => 'DL', 'Status' => 'Delivered']],
            ], headers: $token === null ? [] : ['X-Delhivery-Token' => $token]),
            'shiprocket' => $this->postWebhook($provider, [
                'awb' => $consignment,
                'order_id' => '1001_'.$hostOrderReference,
                'current_status' => 'DELIVERED',
            ], headers: $token === null ? [] : ['x-api-key' => $token]),
        };
    }

    private function postWebhook(string $provider, array $payload, array $headers = [], array $query = [], ?CourierOwner $owner = null): TestResponse
    {
        $slug = $this->app->make(config("courier.providers.{$provider}"))->webhookSlug();
        $uri = '/courier/webhook/'.$slug.($owner === null ? '' : '/'.$owner->routeKey());

        if ($query !== []) {
            $uri .= '?'.http_build_query($query);
        }

        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', $uri, [], [], [], $server, json_encode($payload, JSON_PRETTY_PRINT));
    }

    private function lalamovePayload(
        string $status = 'COMPLETED',
        ?string $secret = self::LALAMOVE_API_SECRET,
        string $apiKey = self::LALAMOVE_API_KEY,
        string $path = '/courier/webhook/lalamove',
        ?string $hostOrderReference = null,
    ): array {
        $order = [
            'orderId' => self::CONSIGNMENT,
            'shareLink' => 'https://share.sandbox.lalamove.com?HK100&lang=zh_HK&sign=e38899e5940473bf',
            'market' => 'HK_HKG',
            'driverId' => '',
            'previousStatus' => 'ON_GOING',
            'status' => $status,
            'stops' => [],
            'location' => ['lat' => 22.5758304, 'lng' => 114.0551593],
        ];

        if ($hostOrderReference !== null) {
            $order['metadata'] = ['hostOrderReference' => $hostOrderReference];
        }

        return $this->signedLalamovePayload(eventType: 'ORDER_STATUS_CHANGED', data: ['order' => $order, 'updatedAt' => '2026-04-01T15:10.00Z'], secret: $secret, apiKey: $apiKey, path: $path);
    }

    private function signedLalamovePayload(string $eventType, array $data, ?string $secret = self::LALAMOVE_API_SECRET, string $apiKey = self::LALAMOVE_API_KEY, string $path = '/courier/webhook/lalamove'): array
    {
        $timestamp = 1775027436;
        $body = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [
            'apiKey' => $apiKey,
            'timestamp' => $timestamp,
            'signature' => hash_hmac('sha256', $timestamp."\r\nPOST\r\n".$path."\r\n\r\n".$body, (string) $secret),
            'eventId' => 'DFAF4ABA-B8EA-4CD8-9A9E-F0BEDA70C803',
            'eventType' => $eventType,
            'eventVersion' => 'v3',
            'data' => $data,
        ];
    }

    private function configureLalamove(?CourierOwner $owner = null): void
    {
        $this->configure('lalamove', ['api_key' => self::LALAMOVE_API_KEY, 'api_secret' => self::LALAMOVE_API_SECRET], $owner);
    }

    private function configure(string $provider, array $credentials, ?CourierOwner $owner = null): void
    {
        $owner ??= CourierOwner::platform();

        CourierProviderSetting::create([
            'owner_type' => $owner->type,
            'owner_id' => $owner->id,
            'business_module' => $owner->businessModule,
            'provider' => $provider,
            'credentials' => [...$this->requiredCredentialDefaults(provider: $provider), ...$credentials],
            'settings' => ['environment' => CourierProvider::ENVIRONMENT_SANDBOX],
            'is_active' => true,
        ]);
    }

    private function requiredCredentialDefaults(string $provider): array
    {
        $defaults = [];

        foreach (app(ProviderRegistry::class)->driver($provider)->credentialFields() as $field) {
            if (! empty($field['required'])) {
                $defaults[$field['key']] = ($field['type'] ?? 'text') === 'select'
                    ? (string) ($field['options'][0]['id'] ?? '')
                    : 'value-for-'.$field['key'];
            }
        }

        return $defaults;
    }

    private function recordShipment(string $provider, ?CourierOwner $owner = null): CourierShipment
    {
        $owner ??= CourierOwner::platform();

        return CourierShipment::create([
            'owner_type' => $owner->type,
            'owner_id' => $owner->id,
            'business_module' => $owner->businessModule,
            'provider' => $provider,
            'consignment_id' => self::CONSIGNMENT,
            'host_order_reference' => self::ORDER,
            'status' => ShipmentStatus::Pending,
        ]);
    }
}

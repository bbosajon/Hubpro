<?php

namespace Modules\Courier\Tests\Unit;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Modules\Courier\app\Enums\ShipmentStatus;
use Modules\Courier\app\Events\ShipmentStatusUpdated;
use Modules\Courier\app\Models\CourierTrackingEvent;
use Modules\Courier\app\Models\CourierWebhookLog;
use Modules\Courier\app\Services\New\CourierService;
use Modules\Courier\app\Support\WebhookSecretRedactor;
use Modules\Courier\Tests\Concerns\CourierWebhookFixtures;
use Modules\Courier\Tests\CourierTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
class WebhookLogRedactionTest extends CourierTestCase
{
    use CourierWebhookFixtures;

    private const MARKER = WebhookSecretRedactor::REDACTED_MARKER;

    private const WRONG_SECRET = 'guessed-carrier-secret';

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
            'pathao header' => ['pathao', 'webhook_secret', 'headers', 'x-pathao-signature'],
            'redx query' => ['redx', 'webhook_token', 'payload', 'token'],
            'delhivery header' => ['delhivery', 'webhook_token', 'headers', 'x-delhivery-token'],
            'shiprocket header' => ['shiprocket', 'webhook_token', 'headers', 'x-api-key'],
        ];
    }

    #[DataProvider('tokenProviders')]
    public function test_a_verified_webhook_is_applied_and_logged_without_its_secret(string $provider, string $credentialKey, string $column, string $secretKey): void
    {
        $this->configure($provider, [$credentialKey => self::SECRET]);
        $shipment = $this->recordShipment($provider);

        $this->sendTokenWebhook($provider, token: self::SECRET)->assertSuccessful();

        $this->assertSame(ShipmentStatus::Delivered, $shipment->fresh()->status);
        $log = $this->onlyLog();
        $this->assertTrue($log->verified);
        $this->assertRedactedValue($log->{$column}[$secretKey]);
        $this->assertSecretAbsent(self::SECRET);
        $this->assertStringContainsString(self::CONSIGNMENT, json_encode($log->payload));
        $this->assertStringContainsString(self::CONSIGNMENT, json_encode($shipment->trackingEvents()->sole()->payload));
    }

    #[DataProvider('tokenProviders')]
    public function test_a_refused_webhook_is_logged_without_the_secret_it_carried(string $provider, string $credentialKey, string $column, string $secretKey): void
    {
        $this->configure($provider, [$credentialKey => self::SECRET]);
        $shipment = $this->recordShipment($provider);

        $this->sendTokenWebhook($provider, token: self::WRONG_SECRET)->assertUnauthorized();

        $this->assertSame(ShipmentStatus::Pending, $shipment->fresh()->status);
        $log = $this->onlyLog();
        $this->assertFalse($log->verified);
        $this->assertRedactedValue($log->{$column}[$secretKey]);
        $this->assertSecretAbsent(self::WRONG_SECRET);
        $this->assertStringContainsString(self::CONSIGNMENT, json_encode($log->payload));
    }

    public function test_a_delhivery_token_sent_on_the_query_string_is_redacted_and_still_verifies(): void
    {
        $this->configure('delhivery', ['webhook_token' => self::SECRET]);
        $shipment = $this->recordShipment('delhivery');

        $this->postWebhook('delhivery', [
            'Shipment' => ['AWB' => self::CONSIGNMENT, 'Status' => ['StatusType' => 'DL', 'Status' => 'Delivered']],
        ], query: ['token' => self::SECRET])->assertSuccessful();

        $this->assertSame(ShipmentStatus::Delivered, $shipment->fresh()->status);
        $log = $this->onlyLog();
        $this->assertSame(self::MARKER, $log->payload['token']);
        $this->assertSame(self::CONSIGNMENT, $log->payload['Shipment']['AWB']);
        $this->assertSame('Delivered', $log->payload['Shipment']['Status']['Status']);
        $this->assertSame(self::MARKER, $shipment->trackingEvents()->sole()->payload['token']);
        $this->assertSecretAbsent(self::SECRET);
    }

    public function test_a_signed_lalamove_webhook_is_applied_and_logged_without_its_api_key_or_signature(): void
    {
        $this->configureLalamove();
        $shipment = $this->recordShipment('lalamove');
        $payload = $this->lalamovePayload();

        $this->postWebhook('lalamove', $payload)->assertOk();

        $this->assertSame(ShipmentStatus::Delivered, $shipment->fresh()->status);
        $log = $this->onlyLog();
        $this->assertTrue($log->verified);
        $this->assertSame(self::MARKER, $log->payload['apiKey']);
        $this->assertSame(self::MARKER, $log->payload['signature']);
        $this->assertSame(self::CONSIGNMENT, $log->payload['data']['order']['orderId']);
        $this->assertSame('COMPLETED', $log->payload['data']['order']['status']);
        $this->assertSame($payload['timestamp'], $log->payload['timestamp']);
        $trackingPayload = $shipment->trackingEvents()->sole()->payload;
        $this->assertSame(self::MARKER, $trackingPayload['apiKey']);
        $this->assertSame(self::MARKER, $trackingPayload['signature']);
        $this->assertSame(self::CONSIGNMENT, $trackingPayload['data']['order']['orderId']);
        $this->assertSecretAbsent(self::LALAMOVE_API_KEY);
        $this->assertSecretAbsent($payload['signature']);
    }

    public function test_a_lalamove_webhook_signed_with_another_secret_is_logged_without_its_api_key_or_signature(): void
    {
        $this->configureLalamove();
        $payload = $this->lalamovePayload(secret: 'attacker-secret');

        $this->postWebhook('lalamove', $payload)->assertUnauthorized();

        $log = $this->onlyLog();
        $this->assertFalse($log->verified);
        $this->assertSame(self::MARKER, $log->payload['apiKey']);
        $this->assertSame(self::MARKER, $log->payload['signature']);
        $this->assertSame(self::CONSIGNMENT, $log->payload['data']['order']['orderId']);
        $this->assertSecretAbsent($payload['signature']);
    }

    public function test_secret_body_keys_are_redacted_at_any_depth_and_in_any_case(): void
    {
        $this->configure('redx', ['webhook_token' => self::SECRET]);
        $this->recordShipment('redx');

        $this->postWebhook('redx', [
            'tracking_number' => self::CONSIGNMENT,
            'status' => 'delivered',
            'meta' => ['auth' => ['Password' => 'nested-password', 'API_KEY' => 'nested-api-key', 'Secret' => ['value' => 'nested-secret']]],
        ], query: ['token' => self::SECRET])->assertSuccessful();

        $log = $this->onlyLog();
        $this->assertSame(self::MARKER, $log->payload['meta']['auth']['Password']);
        $this->assertSame(self::MARKER, $log->payload['meta']['auth']['API_KEY']);
        $this->assertSame(['value' => self::MARKER], $log->payload['meta']['auth']['Secret']);
        $this->assertSame('delivered', $log->payload['status']);
        foreach (['nested-password', 'nested-api-key', 'nested-secret', self::SECRET] as $secret) {
            $this->assertSecretAbsent($secret);
        }
    }

    public function test_generic_credential_headers_are_redacted_and_ordinary_headers_kept(): void
    {
        $this->configure('shiprocket', ['webhook_token' => self::SECRET]);
        $this->recordShipment('shiprocket');

        $this->postWebhook('shiprocket', ['awb' => self::CONSIGNMENT, 'current_status' => 'DELIVERED'], headers: [
            'X-API-KEY' => self::SECRET,
            'Authorization' => 'Bearer header-bearer-token',
            'Cookie' => 'session=header-cookie-value',
            'X-Request-Id' => 'carrier-request-77',
        ])->assertSuccessful();

        $log = $this->onlyLog();
        $this->assertTrue($log->verified);
        $this->assertSame([self::MARKER], $log->headers['authorization']);
        $this->assertSame([self::MARKER], $log->headers['cookie']);
        $this->assertSame([self::MARKER], $log->headers['x-api-key']);
        $this->assertSame(['carrier-request-77'], $log->headers['x-request-id']);
        foreach (['header-bearer-token', 'header-cookie-value', self::SECRET] as $secret) {
            $this->assertSecretAbsent($secret);
        }
    }

    public function test_unlisted_credential_looking_headers_are_redacted_and_plain_headers_kept(): void
    {
        $redactor = new WebhookSecretRedactor;

        $this->assertSame([
            'X-Shiprocket-Token' => [self::MARKER],
            'X-Request-Id' => ['carrier-request-77'],
        ], $redactor->redactHeaders(headers: [
            'X-Shiprocket-Token' => ['t'],
            'X-Request-Id' => ['carrier-request-77'],
        ]));
    }

    public function test_the_redactor_matches_header_names_and_field_names_case_insensitively(): void
    {
        $redactor = new WebhookSecretRedactor;

        $this->assertSame([
            'X-API-KEY' => [self::MARKER],
            'X-Pathao-Signature' => [self::MARKER],
            'AUTHORIZATION' => [self::MARKER],
            'Content-Type' => ['application/json'],
        ], $redactor->redactHeaders(headers: [
            'X-API-KEY' => ['k'],
            'X-Pathao-Signature' => ['s'],
            'AUTHORIZATION' => ['Bearer t'],
            'Content-Type' => ['application/json'],
        ]));

        $this->assertSame([
            'ApiKey' => self::MARKER,
            'SIGNATURE' => self::MARKER,
            'Token' => self::MARKER,
            'secret' => self::MARKER,
            'awb' => self::CONSIGNMENT,
            'blank_token' => ['token' => ''],
            'scans' => [['status' => 'DELIVERED', 'key' => self::MARKER]],
        ], $redactor->redactFields(fields: [
            'ApiKey' => 'k',
            'SIGNATURE' => 's',
            'Token' => 't',
            'secret' => 'nepal-can-move-secret',
            'awb' => self::CONSIGNMENT,
            'blank_token' => ['token' => ''],
            'scans' => [['status' => 'DELIVERED', 'key' => 'k']],
        ]));
    }

    public function test_the_cleanup_migration_redacts_existing_rows_once_and_keeps_their_data(): void
    {
        $shipment = $this->recordShipment('lalamove');
        $loggedAt = Carbon::parse('2026-10-20 10:00:00');
        $log = CourierWebhookLog::create([
            'provider' => 'redx',
            'verified' => true,
            'headers' => ['x-api-key' => [self::SECRET], 'authorization' => ['Bearer stored-bearer'], 'x-request-id' => ['carrier-request-77']],
            'payload' => ['token' => self::SECRET, 'tracking_number' => self::CONSIGNMENT, 'status' => 'delivered', 'meta' => ['signature' => 'stored-signature']],
        ]);
        $log->forceFill(['created_at' => $loggedAt, 'updated_at' => $loggedAt])->saveQuietly();
        $trackingEvent = $shipment->trackingEvents()->create([
            'status' => ShipmentStatus::Delivered,
            'payload' => ['apiKey' => self::LALAMOVE_API_KEY, 'signature' => 'stored-signature', 'data' => ['order' => ['orderId' => self::CONSIGNMENT]]],
        ]);
        $cleanLog = CourierWebhookLog::create(['provider' => 'pathao', 'verified' => true, 'headers' => ['x-request-id' => ['clean']], 'payload' => ['consignment_id' => self::CONSIGNMENT]]);

        $this->runCourierUpdateStep(step: 'redactStoredWebhookSecrets');

        $log->refresh();
        $this->assertSame([self::MARKER], $log->headers['x-api-key']);
        $this->assertSame([self::MARKER], $log->headers['authorization']);
        $this->assertSame(['carrier-request-77'], $log->headers['x-request-id']);
        $this->assertSame(self::MARKER, $log->payload['token']);
        $this->assertSame(self::MARKER, $log->payload['meta']['signature']);
        $this->assertSame(self::CONSIGNMENT, $log->payload['tracking_number']);
        $this->assertSame('delivered', $log->payload['status']);
        $this->assertTrue($log->updated_at->equalTo($loggedAt));
        $trackingPayload = $trackingEvent->fresh()->payload;
        $this->assertSame(self::MARKER, $trackingPayload['apiKey']);
        $this->assertSame(self::MARKER, $trackingPayload['signature']);
        $this->assertSame(self::CONSIGNMENT, $trackingPayload['data']['order']['orderId']);
        $this->assertSame(['x-request-id' => ['clean']], $cleanLog->fresh()->headers);
        foreach ([self::SECRET, 'stored-bearer', 'stored-signature', self::LALAMOVE_API_KEY] as $secret) {
            $this->assertSecretAbsent($secret);
        }

        $redactedLog = $log->getAttributes();
        $redactedTrackingEvent = $trackingEvent->fresh()->getAttributes();

        $this->runCourierUpdateStep(step: 'redactStoredWebhookSecrets');

        $this->assertSame(0, $this->app->make(CourierService::class)->redactStoredWebhookSecrets());
        $this->assertSame($redactedLog, $log->fresh()->getAttributes());
        $this->assertSame($redactedTrackingEvent, $trackingEvent->fresh()->getAttributes());
    }

    private function onlyLog(): CourierWebhookLog
    {
        return CourierWebhookLog::query()->sole();
    }

    private function assertRedactedValue(mixed $value): void
    {
        $this->assertSame(self::MARKER, is_array($value) ? ($value[0] ?? null) : $value);
    }

    private function assertSecretAbsent(string $secret): void
    {
        foreach (CourierWebhookLog::query()->get() as $log) {
            $this->assertStringNotContainsString($secret, json_encode([$log->headers, $log->payload]));
        }

        foreach (CourierTrackingEvent::query()->get() as $trackingEvent) {
            $this->assertStringNotContainsString($secret, json_encode($trackingEvent->payload));
        }
    }
}

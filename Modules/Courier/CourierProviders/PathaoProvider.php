<?php

namespace Modules\Courier\CourierProviders;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Modules\Courier\app\DataTransferObjects\Requests\OrderData;
use Modules\Courier\app\DataTransferObjects\Requests\QuoteData;
use Modules\Courier\app\DataTransferObjects\Responses\Location;
use Modules\Courier\app\DataTransferObjects\Responses\QuoteResult;
use Modules\Courier\app\DataTransferObjects\Responses\ShipmentResult;
use Modules\Courier\app\DataTransferObjects\Responses\WebhookEvent;
use Modules\Courier\app\Enums\ShipmentStatus;
use Modules\Courier\CourierProviders\Contracts\CalculatesPrice;
use Modules\Courier\CourierProviders\Contracts\CreatesOrders;
use Modules\Courier\CourierProviders\Contracts\HandlesWebhooks;
use Modules\Courier\CourierProviders\Contracts\ProvidesOrderInfo;
use Modules\Courier\CourierProviders\Contracts\ProvidesStores;
use Modules\Courier\CourierProviders\Contracts\ResolvesLocations;

class PathaoProvider extends CourierProvider implements CalculatesPrice, CreatesOrders, HandlesWebhooks, ProvidesOrderInfo, ProvidesStores, ResolvesLocations
{
    protected const DELIVERY_TYPE_NORMAL = 48;

    protected const DELIVERY_TYPE_ON_DEMAND = 12;

    protected const ITEM_TYPE_PARCEL = 2;

    protected const MIN_WEIGHT_KG = 0.5;

    protected const MAX_WEIGHT_KG = 10.0;

    protected const COD_AMOUNT_DECIMALS = 0;

    protected const MIN_ITEM_QUANTITY = 1;

    private const PHONE_CALLING_CODE = '880';

    private const PHONE_TRUNK_PREFIX = '0';

    private const PHONE_INTERNATIONAL_PREFIX = '00';

    private const PHONE_MINIMUM_SUBSCRIBER_DIGITS = 7;

    protected const CURRENCY = 'BDT';

    private const WEBHOOK_INTEGRATION_EVENT = 'webhook_integration';

    private const WEBHOOK_INTEGRATION_HEADER = 'X-Pathao-Merchant-Webhook-Integration-Secret';

    private const WEBHOOK_INTEGRATION_SECRET = 'f3992ecc-59da-4cbe-a049-a13da2018d51';

    private const COD_SETTLEMENT_STATUSES = ['paid', 'payment-invoice'];

    public function deliveryTypes(): array
    {
        return [
            self::DELIVERY_TYPE_NORMAL => 'Standard Delivery',
            self::DELIVERY_TYPE_ON_DEMAND => 'On Demand Delivery',
        ];
    }

    public function resolveDeliveryType(?string $selected): string
    {
        return blank($selected) ? (string) self::DELIVERY_TYPE_NORMAL : $selected;
    }

    public function currency(): string
    {
        return self::CURRENCY;
    }

    public function minimumWeight(): float
    {
        return self::MIN_WEIGHT_KG;
    }

    public function maximumWeight(): float
    {
        return self::MAX_WEIGHT_KG;
    }

    public function codAmountDecimals(): int
    {
        return self::COD_AMOUNT_DECIMALS;
    }

    public function getName(): string
    {
        return 'pathao';
    }

    protected function displayName(): string
    {
        return 'Pathao';
    }

    public function supportedCountries(): array
    {
        return ['BD'];
    }

    public function baseUrls(): array
    {
        return [
            self::ENVIRONMENT_SANDBOX => 'https://courier-api-sandbox.pathao.com',
            self::ENVIRONMENT_LIVE => 'https://api-hermes.pathao.com',
        ];
    }

    public function credentialFields(): array
    {
        return [
            ['key' => 'client_id', 'label' => 'Client ID', 'type' => 'text', 'required' => true, 'placeholder' => 'Ex: 7f3c9a1e4b62', 'help' => 'Issued by Pathao for your merchant account.'],
            ['key' => 'client_secret', 'label' => 'Client Secret', 'type' => 'password', 'required' => true, 'placeholder' => 'Ex: wJ8kQ2mR5tV9xZ1bN4cL7pS0dF3gH6jA', 'help' => 'Issued alongside the Client ID.'],
            ['key' => 'username', 'label' => 'Pathao Account Email', 'type' => 'text', 'required' => true, 'placeholder' => 'Ex: merchant@example.com', 'help' => 'The email you sign in to your Pathao merchant panel with.'],
            ['key' => 'password', 'label' => 'Pathao Account Password', 'type' => 'password', 'required' => true, 'help' => 'The password you sign in to your Pathao merchant panel with.'],
            ['key' => 'store_id', 'label' => 'Default Pickup Store ID', 'type' => 'text', 'required' => false, 'placeholder' => 'Ex: 148126', 'help' => 'Default Pathao store ID, from your Pathao merchant panel.'],
            ['key' => 'webhook_secret', 'label' => 'Webhook Verification Secret', 'type' => 'password', 'required' => false, 'placeholder' => 'Ex: p4th40-h00k-2f9c', 'help' => 'A secret you choose. Pathao sends it back with updates.'],
        ];
    }

    protected function defaultHeaders(): array
    {
        return ['Authorization' => 'Bearer '.$this->token()];
    }

    public function createOrder(OrderData $data): ShipmentResult
    {
        $payload = array_filter([
            'store_id' => $this->catalogId(value: $data->providerStoreId ?? ($this->credentials['store_id'] ?? null)),
            'merchant_order_id' => $data->hostOrderReference,
            'recipient_name' => trim($data->recipient->name),
            'recipient_phone' => $this->nationalPhoneNumber(phone: $data->recipient->phone),
            'recipient_address' => trim($data->recipient->address),
            'recipient_city' => $this->catalogId(value: $data->recipient->cityId),
            'recipient_zone' => $this->catalogId(value: $data->recipient->zoneId),
            'recipient_area' => $this->catalogId(value: $data->recipient->areaId),
            'delivery_type' => (int) $this->resolveDeliveryType($data->meta['delivery_type'] ?? null),
            'item_type' => (int) ($data->meta['item_type'] ?? self::ITEM_TYPE_PARCEL),
            'special_instruction' => $data->note,
            'item_quantity' => max(self::MIN_ITEM_QUANTITY, (int) ($data->quantity ?? count($data->items))),
            'item_weight' => max($this->minimumWeight(), $data->weight),
            'amount_to_collect' => $this->amountToCollect(codAmount: $data->codAmount),
            'item_description' => $data->itemDescription,
        ], static fn ($v) => $v !== null);

        $response = $this->post('/aladdin/api/v1/orders', $payload);

        if ($response->failed()) {
            $this->failFromResponse($response);
        }

        $order = (array) $response->json('data', []);

        return new ShipmentResult(
            consignmentId: (string) ($order['consignment_id'] ?? ''),
            status: $this->mapStatus($order['order_status'] ?? 'pending'),
            hostOrderReference: $order['merchant_order_id'] ?? $data->hostOrderReference,
            deliveryFee: isset($order['delivery_fee']) ? (float) $order['delivery_fee'] : null,
            codAmount: (float) $payload['amount_to_collect'],
            raw: $order,
        );
    }

    private function amountToCollect(float $codAmount): int
    {
        return (int) round(max(0.0, $codAmount));
    }

    private function catalogId(mixed $value): int|string|null
    {
        if ($value === null || $value === '') {
            return null;
        }

        return ctype_digit((string) $value) ? (int) $value : (string) $value;
    }

    protected function phoneCallingCode(): string
    {
        return self::PHONE_CALLING_CODE;
    }

    protected function phoneTrunkPrefix(): string
    {
        return self::PHONE_TRUNK_PREFIX;
    }

    private function nationalPhoneNumber(string $phone): string
    {
        $digits = (string) preg_replace('/\D+/', '', $phone);

        if (str_starts_with($digits, self::PHONE_INTERNATIONAL_PREFIX)) {
            $digits = substr($digits, strlen(self::PHONE_INTERNATIONAL_PREFIX));
        }

        $callingCode = $this->phoneCallingCode();

        if (str_starts_with($digits, $callingCode) && strlen($digits) - strlen($callingCode) >= self::PHONE_MINIMUM_SUBSCRIBER_DIGITS) {
            $subscriber = substr($digits, strlen($callingCode));
            $trunkPrefix = $this->phoneTrunkPrefix();
            $digits = str_starts_with($subscriber, $trunkPrefix) ? $subscriber : $trunkPrefix.$subscriber;
        }

        return $digits === '' ? trim($phone) : $digits;
    }

    public function getOrderDetails(string $consignmentId): ShipmentResult
    {
        return $this->orderInfo($consignmentId);
    }

    public function getOrderShortInfo(string $consignmentId): ShipmentResult
    {
        return $this->orderInfo($consignmentId);
    }

    public function getOrderStatus(string $consignmentId): ShipmentResult
    {
        return $this->orderInfo($consignmentId);
    }

    private function orderInfo(string $consignmentId): ShipmentResult
    {
        $response = $this->get("/aladdin/api/v1/orders/{$consignmentId}/info");

        if ($response->failed()) {
            $this->failFromResponse($response);
        }

        $order = (array) $response->json('data', []);

        return new ShipmentResult(
            consignmentId: $consignmentId,
            status: $this->mapStatus((string) ($order['order_status_slug'] ?? $order['order_status'] ?? 'unknown')),
            hostOrderReference: $order['merchant_order_id'] ?? null,
            raw: $order,
        );
    }

    public function getStores(): array
    {
        $response = $this->get('/aladdin/api/v1/stores');

        if ($response->failed()) {
            $this->failFromResponse($response);
        }

        $rows = $response->json('data.data') ?? $response->json('data') ?? [];

        return $this->storeLocations($rows, 'store_id', 'store_name', 'store_address');
    }

    public function getCities(): array
    {
        return $this->locations('/aladdin/api/v1/city-list', 'city_id', 'city_name', 'city');
    }

    public function getZones(string $cityId): array
    {
        return $this->locations("/aladdin/api/v1/cities/{$cityId}/zone-list", 'zone_id', 'zone_name', 'zone', $cityId);
    }

    public function getAreas(string $zoneId): array
    {
        return $this->locations("/aladdin/api/v1/zones/{$zoneId}/area-list", 'area_id', 'area_name', 'area', $zoneId);
    }

    private function locations(string $uri, string $idKey, string $nameKey, string $level, ?string $parentId = null): array
    {
        $response = $this->get($uri);

        if ($response->failed()) {
            $this->failFromResponse($response);
        }

        $rows = $response->json('data.data') ?? $response->json('data') ?? [];

        return array_map(static fn (array $row) => new Location(
            id: (string) $row[$idKey],
            name: (string) $row[$nameKey],
            level: $level,
            parentId: $parentId,
            raw: $row,
        ), $rows);
    }

    public function calculatePrice(QuoteData $data): QuoteResult
    {
        $payload = array_filter([
            'store_id' => $data->meta['store_id'] ?? ($this->credentials['store_id'] ?? null),
            'item_type' => $data->meta['item_type'] ?? self::ITEM_TYPE_PARCEL,
            'delivery_type' => (int) $this->resolveDeliveryType($data->deliveryType),
            'item_weight' => max($this->minimumWeight(), $data->weight),
            'recipient_city' => $data->toCityId,
            'recipient_zone' => $data->toZoneId,
        ], static fn ($v) => $v !== null);

        $response = $this->post('/aladdin/api/v1/merchant/price-plan', $payload);

        if ($response->failed()) {
            $this->failFromResponse($response);
        }

        $plan = (array) $response->json('data', []);

        return new QuoteResult(
            totalCost: (float) ($plan['final_price'] ?? $plan['price'] ?? 0),
            baseFee: isset($plan['price']) ? (float) $plan['price'] : null,
            currency: $this->currency(),
            raw: $plan,
        );
    }

    public function verifyWebhook(Request $request): bool
    {
        return $this->webhookSecretMatches(
            configured: $this->credentials['webhook_secret'] ?? null,
            provided: $request->header('X-PATHAO-Signature'),
        );
    }

    public function parseWebhook(Request $request): WebhookEvent
    {
        $status = (string) ($request->input('order_status_slug') ?? $request->input('order_status') ?? $request->input('event') ?? 'unknown');

        return new WebhookEvent(
            consignmentId: (string) $request->input('consignment_id', ''),
            status: $this->mapStatus($status),
            hostOrderReference: $request->input('merchant_order_id'),
            occurredAt: $request->input('timestamp') ?? $request->input('updated_at'),
            raw: $request->all(),
            isCodSettlement: $this->isCodSettlement(status: $status, paymentStatus: (string) $request->input('payment_status', '')),
        );
    }

    public function isWebhookHandshake(Request $request): bool
    {
        return $request->input('event') === self::WEBHOOK_INTEGRATION_EVENT;
    }

    public function webhookAcknowledgement(): array
    {
        return [
            'status' => 202,
            'headers' => [self::WEBHOOK_INTEGRATION_HEADER => self::WEBHOOK_INTEGRATION_SECRET],
            'body' => '',
        ];
    }

    private function isCodSettlement(string $status, string $paymentStatus): bool
    {
        return in_array($this->statusKey(raw: $status), self::COD_SETTLEMENT_STATUSES, true)
            || strcasecmp(trim($paymentStatus), 'paid') === 0;
    }

    protected function hasConnectionProbe(): bool
    {
        return true;
    }

    protected function probeConnection(): ?bool
    {
        return $this->isConfiguredStoreListed(credentialKey: 'store_id');
    }

    protected function token(): string
    {
        $key = $this->tokenCacheKey();

        if ($cached = $this->cachedToken(key: $key)) {
            return $cached;
        }

        $request = $this->timedRequest()
            ->baseUrl($this->baseUrl())
            ->acceptJson();

        if ($this->usesCustomHost()) {
            $request = $request->withOptions($this->pinnedHostOptions());
        }

        $response = $request->post('/aladdin/api/v1/issue-token', [
            'client_id' => $this->credentials['client_id'] ?? '',
            'client_secret' => $this->credentials['client_secret'] ?? '',
            'username' => $this->credentials['username'] ?? '',
            'password' => $this->credentials['password'] ?? '',
            'grant_type' => $this->credentials['grant_type'] ?? 'password',
        ]);

        if (! $response->successful()) {
            $this->failFromResponse($response);
        }

        $token = (string) $response->json('access_token');
        $ttl = max(60, (int) $response->json('expires_in', 3000) - 60);
        $this->cacheToken(key: $key, token: $token, ttl: $ttl);

        return $token;
    }

    private function tokenCacheKey(): string
    {
        return 'courier.pathao.token.'.md5(json_encode($this->credentials).'|'.$this->baseUrl());
    }

    private function forgetToken(): void
    {
        Cache::forget($this->tokenCacheKey());
    }

    private function get(string $uri): Response
    {
        return $this->withAuthRetry(fn (PendingRequest $http): Response => $http->get($uri));
    }

    private function post(string $uri, array $payload = []): Response
    {
        return $this->withAuthRetry(fn (PendingRequest $http): Response => $http->post($uri, $payload));
    }

    private function withAuthRetry(callable $call): Response
    {
        $response = $call($this->http());

        if ($response->status() === 401) {
            $this->forgetToken();
            $response = $call($this->http());
        }

        return $response;
    }

    protected function mapStatus(string $raw): ShipmentStatus
    {
        return match ($this->statusKey(raw: $raw)) {
            'pending', 'created', 'order-created' => ShipmentStatus::Pending,
            'pickup-requested', 'assigned-for-pickup' => ShipmentStatus::PickupRequested,
            'pickup', 'picked', 'picked-up' => ShipmentStatus::PickedUp,
            'at-the-sorting-hub', 'received-at-last-mile-hub' => ShipmentStatus::AtHub,
            'in-transit' => ShipmentStatus::InTransit,
            'assigned-for-delivery' => ShipmentStatus::OutForDelivery,
            'delivered' => ShipmentStatus::Delivered,
            'partial-delivery', 'partial-delivered' => ShipmentStatus::PartialDelivered,
            'return-id-created', 'return-in-transit' => ShipmentStatus::ReturnInitiated,
            'return', 'returned', 'paid-return', 'returned-to-merchant' => ShipmentStatus::Returned,
            'delivery-failed', 'pickup-failed' => ShipmentStatus::Failed,
            'on-hold' => ShipmentStatus::OnHold,
            'cancelled', 'pickup-cancelled' => ShipmentStatus::Cancelled,
            default => ShipmentStatus::Unknown,
        };
    }

    private function statusKey(string $raw): string
    {
        return str_replace(['order.', '_', ' '], ['', '-', '-'], strtolower(trim($raw)));
    }
}

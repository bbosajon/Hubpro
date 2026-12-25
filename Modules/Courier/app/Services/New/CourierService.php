<?php

namespace Modules\Courier\app\Services\New;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Courier\app\Contracts\CourierCodAmountResolver;
use Modules\Courier\app\Contracts\CourierShipmentAccessResolver;
use Modules\Courier\app\DataTransferObjects\Requests\OrderData;
use Modules\Courier\app\DataTransferObjects\Requests\QuoteData;
use Modules\Courier\app\DataTransferObjects\Responses\CodInfo;
use Modules\Courier\app\DataTransferObjects\Responses\QuoteResult;
use Modules\Courier\app\DataTransferObjects\Responses\ShipmentResult;
use Modules\Courier\app\DataTransferObjects\Responses\WebhookEvent;
use Modules\Courier\app\Enums\ShipmentStatus;
use Modules\Courier\app\Events\ShipmentCodRemitted;
use Modules\Courier\app\Events\ShipmentDispatched;
use Modules\Courier\app\Events\ShipmentStatusUpdated;
use Modules\Courier\app\Exceptions\CourierException;
use Modules\Courier\app\Exceptions\UnsupportedCourierOperationException;
use Modules\Courier\app\Models\CourierShipment;
use Modules\Courier\app\Models\CourierTrackingEvent;
use Modules\Courier\app\Models\CourierWebhookLog;
use Modules\Courier\app\Support\WebhookSecretRedactor;
use Modules\Courier\app\ValueObjects\CourierOwner;
use Modules\Courier\CourierProviders\Contracts\CalculatesPrice;
use Modules\Courier\CourierProviders\Contracts\CancelsOrders;
use Modules\Courier\CourierProviders\Contracts\CollectsCod;
use Modules\Courier\CourierProviders\Contracts\CreatesOrders;
use Modules\Courier\CourierProviders\Contracts\EstimatesDeliveryCharge;
use Modules\Courier\CourierProviders\Contracts\HandlesBatchWebhooks;
use Modules\Courier\CourierProviders\Contracts\HandlesWebhooks;
use Modules\Courier\CourierProviders\Contracts\ProvidesOrderInfo;
use Modules\Courier\CourierProviders\Contracts\TracksOrders;
use Modules\Courier\CourierProviders\Contracts\UpdatesOrders;
use Modules\Courier\CourierProviders\CourierProvider;
use Throwable;

class CourierService
{
    private const REDACTION_CHUNK_SIZE = 500;

    private const STATUS_SYNC_WINDOW_DAYS = 60;

    private const SHIP_LOCK_SECONDS = 180;

    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly CourierShipmentAccessResolver $shipmentAccess,
        private readonly WebhookSecretRedactor $secretRedactor,
    ) {}

    public function isEnabled(): bool
    {
        return $this->providers->enabled() !== [];
    }

    public function shipmentFor(string $hostOrderReference): ?CourierShipment
    {
        return CourierShipment::query()
            ->forHostReference($hostOrderReference)
            ->active()
            ->latest()
            ->first();
    }

    public function activeShipmentForOwner(string $hostOrderReference, ?CourierOwner $owner = null): ?CourierShipment
    {
        return CourierShipment::query()
            ->forHostReference($hostOrderReference)
            ->forOwner($owner ?? $this->providers->owner())
            ->active()
            ->latest()
            ->first();
    }

    public function ship(OrderData $order, ?string $provider = null, bool $replaceExisting = false): ShipmentResult
    {
        if ($provider === null) {
            $provider = $this->providers->defaultProvider();
        }

        if ($provider === null || ! $this->providers->isProviderEnabled($provider)) {
            throw new CourierException('The selected courier provider is not enabled.');
        }

        $driver = $this->providers->driver($provider);

        if (! $this->shipmentAccess->allowsWrite($driver->owner(), $order->hostOrderReference)) {
            throw new CourierException('This order cannot be sent to a courier from this account.');
        }

        if (! $driver instanceof CreatesOrders) {
            throw UnsupportedCourierOperationException::for($provider, 'create orders');
        }

        if ($order->codAmount > 0 && ! app(CourierCodAmountResolver::class)->canCollectIn(currency: $driver->currency())) {
            throw new CourierException('This delivery partner collects cash in a currency this store has not set up.');
        }

        $bookingLock = Cache::store(config('cache.lock_store'))->lock(name: 'courier:ship:'.$order->hostOrderReference, seconds: self::SHIP_LOCK_SECONDS);

        if (! $bookingLock->get()) {
            throw new CourierException('This order is already being sent to a courier. Please wait a moment and refresh the page.');
        }

        try {
            $result = $this->bookShipment(order: $order, provider: $provider, driver: $driver, replaceExisting: $replaceExisting);
        } finally {
            $bookingLock->release();
        }

        ShipmentDispatched::dispatch(
            $result->hostOrderReference ?? $order->hostOrderReference,
            $provider,
            $this->providers->labelFor($provider),
            $result->consignmentId,
            $result->trackingCode,
        );

        return $result;
    }

    private function bookShipment(OrderData $order, string $provider, CourierProvider&CreatesOrders $driver, bool $replaceExisting): ShipmentResult
    {
        $superseded = $this->shipmentToSupersede($order->hostOrderReference, $provider, $driver->owner(), $replaceExisting);

        $result = $driver->createOrder($order);

        $hostOrderReference = $result->hostOrderReference;

        if ($hostOrderReference === null) {
            $hostOrderReference = $order->hostOrderReference;
        }

        DB::transaction(function () use ($superseded, $driver, $provider, $result, $hostOrderReference, $order): void {
            $this->guardConsignmentIsUnrecorded($driver, $result->consignmentId, $hostOrderReference);

            $superseded?->supersede();

            CourierShipment::create([
                'owner_type' => $driver->owner()->type,
                'owner_id' => $driver->owner()->id,
                'business_module' => $driver->owner()->businessModule,
                'provider' => $provider,
                'consignment_id' => $result->consignmentId,
                'host_order_reference' => $hostOrderReference,
                'tracking_code' => $result->trackingCode,
                'status' => $result->status,
                'delivery_fee' => $result->deliveryFee,
                'cod_amount' => $result->codAmount ?? $order->codAmount,
                'payload' => $result->raw,
                'dispatch_details' => $this->detailsOf(
                    order: $order,
                    deliveryType: $driver->resolveDeliveryType($order->meta['delivery_type'] ?? null),
                ),
            ]);
        });

        return $result;
    }

    private function shipmentToSupersede(string $hostOrderReference, string $provider, CourierOwner $owner, bool $replaceExisting): ?CourierShipment
    {
        $existing = CourierShipment::query()
            ->forHostReference($hostOrderReference)
            ->active()
            ->latest()
            ->first();

        if (! $replaceExisting) {
            if ($existing !== null) {
                throw new CourierException('This order has already been sent to a courier.');
            }

            return null;
        }

        if ($existing === null) {
            throw new CourierException('This order is not assigned to a courier, so there is nothing to switch.');
        }

        if (! $existing->owner()->equals($owner)) {
            throw new CourierException('This order is assigned to a courier account you do not have access to.');
        }

        if ($existing->provider === $provider) {
            throw new CourierException('This order is already assigned to the selected delivery partner.');
        }

        return $existing;
    }

    private function guardConsignmentIsUnrecorded(CourierProvider $driver, string $consignmentId, ?string $hostOrderReference): void
    {
        if ($driver->environment() === CourierProvider::ENVIRONMENT_SANDBOX) {
            return;
        }

        $provider = $driver->getName();

        $recordedElsewhere = CourierShipment::query()
            ->forConsignment($provider, $consignmentId)
            ->where(function ($query) use ($hostOrderReference): void {
                $query->whereNull('host_order_reference')
                    ->orWhere('host_order_reference', '!=', $hostOrderReference);
            })
            ->exists();

        if ($recordedElsewhere) {
            throw new CourierException(sprintf(
                '%s returned consignment %s, which is already recorded against another order. Nothing was changed.',
                $this->providers->labelFor($provider),
                $consignmentId,
            ));
        }
    }

    public function reviseDispatchDetails(OrderData $order, ?CourierOwner $owner = null): CourierShipment
    {
        if ($owner !== null && ! $this->shipmentAccess->allowsWrite($owner, $order->hostOrderReference)) {
            throw new CourierException('This order cannot be revised from this account.');
        }

        $shipment = $this->activeShipmentForOwner($order->hostOrderReference, $owner);

        if ($shipment === null) {
            throw new CourierException('This order is not assigned to a courier, so there is nothing to update.');
        }

        $shipment->update(['dispatch_details' => $this->detailsOf(
            order: $order,
            deliveryType: $order->meta['delivery_type'] ?? $shipment->dispatch_details['delivery_type'] ?? null,
        )]);

        return $shipment;
    }

    private function detailsOf(OrderData $order, ?string $deliveryType): array
    {
        $recipient = $order->recipient;

        return [
            'store_id' => $order->providerStoreId,
            'recipient_name' => $recipient->name,
            'recipient_phone' => $recipient->phone,
            'recipient_address' => $recipient->address,
            'city_id' => $recipient->cityId,
            'zone_id' => $recipient->zoneId,
            'area_id' => $recipient->areaId,
            'country_code' => $recipient->countryCode,
            'postal_code' => $recipient->postalCode,
            'city_name' => $recipient->cityName,
            'state_province' => $recipient->stateProvince,
            'latitude' => $recipient->latitude,
            'longitude' => $recipient->longitude,
            'source_branch' => $recipient->sourceBranchName,
            'source_branch_id' => $recipient->sourceBranchId,
            'destination_branch' => $recipient->destinationBranchName,
            'destination_branch_id' => $recipient->destinationBranchId,
            'weight' => $order->weight,
            'quantity' => $order->quantity,
            'cod_amount' => $order->codAmount,
            'order_value' => $order->meta['order_value'] ?? null,
            'item_description' => $order->itemDescription,
            'delivery_type' => $deliveryType,
            'note' => $order->note,
        ];
    }

    public function getTrackingCodesForHostOrders(array $hostOrderReferences): array
    {
        $references = array_values(array_unique(array_map(static fn (int|string $reference): string => (string) $reference, $hostOrderReferences)));

        if ($references === []) {
            return [];
        }

        $codes = [];

        foreach (CourierShipment::query()->whereIn('host_order_reference', $references)->active()->toBase()->get(['host_order_reference', 'tracking_code', 'consignment_id']) as $shipment) {
            foreach ([$shipment->tracking_code, $shipment->consignment_id] as $code) {
                if ($code !== null && trim((string) $code) !== '') {
                    $codes[$shipment->host_order_reference][] = trim((string) $code);
                }
            }
        }

        return array_map(static fn (array $orderCodes): array => array_values(array_unique($orderCodes)), $codes);
    }

    public function summaryFor(string $hostOrderReference): ?array
    {
        $shipment = $this->shipmentFor($hostOrderReference);

        return $shipment === null ? null : $this->summaryOf($shipment);
    }

    public function shipmentDetailsFor(string $hostOrderReference, ?CourierOwner $viewer = null): ?array
    {
        $shipment = $this->shipmentFor($hostOrderReference);

        if ($shipment === null) {
            return null;
        }

        $summary = $this->summaryOf($shipment);

        return [
            'provider' => $shipment->provider,
            'delivery_partner' => $summary['provider_label'],
            'consignment_id' => $shipment->consignment_id,
            'owner_type' => $shipment->owner_type,
            'owner_id' => (int) $shipment->owner_id,
            'tracking_code' => $shipment->tracking_code,
            'tracking_number' => $summary['tracking_number'],
            'shipment_status' => $summary['status'],
            'shipment_status_label' => $summary['status_label'],
            'status_tone' => $summary['status_tone'],
            'delivery_fee' => $shipment->delivery_fee,
            'tracking_url' => $summary['tracking_url'],
            'dispatched_at' => optional($shipment->created_at)->format('d M Y, h:i A'),
            'can_track' => $this->supportsTracking($shipment->provider, $shipment->owner()),
            'dispatch_details' => $shipment->dispatch_details,
            'can_manage' => $shipment->owner()->equals($viewer ?? $this->providers->owner()),
            'cod_amount' => (float) $shipment->cod_amount,
            'cod_remitted_amount' => $shipment->cod_remitted_amount === null ? null : (float) $shipment->cod_remitted_amount,
            'cod_remitted_at' => optional($shipment->cod_remitted_at)->format('d M Y, h:i A'),
            'suggested_cod_remittance' => max(0.0, (float) $shipment->cod_amount - (float) $shipment->delivery_fee),
            'is_cod_remittance_due' => $this->isCodRemittanceDue($shipment),
            'needs_manual_cancel' => $shipment->manual_cancel_required_at !== null,
        ];
    }

    private function summaryOf(CourierShipment $shipment): array
    {
        $status = $this->statusOf($shipment);
        $payload = is_array($shipment->payload) ? $shipment->payload : [];

        return [
            'provider' => $shipment->provider,
            'provider_label' => $this->providers->labelFor($shipment->provider),
            'tracking_number' => $shipment->tracking_code ?: $shipment->consignment_id,
            'status' => $status->value,
            'status_label' => $status->translatedLabel(),
            'status_tone' => $status->tone(),
            'tracking_url' => $payload['shareLink'] ?? $payload['tracking_url'] ?? null,
        ];
    }

    private function statusOf(CourierShipment $shipment): ShipmentStatus
    {
        $status = $shipment->status;

        if ($status instanceof ShipmentStatus) {
            return $status;
        }

        return ShipmentStatus::tryFrom((string) $status) ?? ShipmentStatus::Unknown;
    }

    public function refreshStatus(string $consignmentId, ?CourierOwner $viewer = null): ?ShipmentStatus
    {
        [$driver, $shipment] = $this->resolveForConsignment($consignmentId, $viewer);

        if ($shipment === null) {
            return null;
        }

        return $this->refreshShipmentStatus(driver: $driver, shipment: $shipment);
    }

    public function syncShipmentStatuses(): int
    {
        $updated = 0;

        CourierShipment::query()
            ->active()
            ->whereNotIn('status', array_map(static fn (ShipmentStatus $status): string => $status->value, ShipmentStatus::SETTLED))
            ->where('created_at', '>=', now()->subDays(self::STATUS_SYNC_WINDOW_DAYS))
            ->orderBy('id')
            ->each(function (CourierShipment $shipment) use (&$updated): void {
                $storedStatus = $this->statusOf($shipment);
                $driver = $this->driverForShipment(shipment: $shipment);

                if ($driver !== null && $this->refreshShipmentStatus(driver: $driver, shipment: $shipment) !== $storedStatus) {
                    $updated++;
                }
            });

        return $updated;
    }

    private function refreshShipmentStatus(CourierProvider $driver, CourierShipment $shipment): ShipmentStatus
    {
        $storedStatus = $this->statusOf($shipment);

        if (! $driver instanceof ProvidesOrderInfo) {
            return $storedStatus;
        }

        $result = rescue(fn (): ShipmentResult => $driver->getOrderStatus($shipment->consignment_id), report: false);

        if ($result === null || $result->status === ShipmentStatus::Unknown || $result->status === $storedStatus) {
            return $storedStatus;
        }

        $movedShipment = $this->moveShipmentStatus(shipment: $shipment, status: $result->status);

        if ($movedShipment === null) {
            return $storedStatus;
        }

        $this->announceShipmentStatus(shipment: $movedShipment);

        return $result->status;
    }

    private function moveShipmentStatus(CourierShipment $shipment, ShipmentStatus $status, ?array $trackingEvent = null): ?CourierShipment
    {
        return DB::transaction(function () use ($shipment, $status, $trackingEvent): ?CourierShipment {
            $lockedShipment = CourierShipment::query()->whereKey($shipment->getKey())->lockForUpdate()->first();

            if ($lockedShipment === null) {
                return null;
            }

            $storedStatus = $this->statusOf($lockedShipment);

            if ($status === $storedStatus || $status->regressesFrom(storedStatus: $storedStatus)) {
                return null;
            }

            if ($trackingEvent !== null) {
                $lockedShipment->trackingEvents()->create($trackingEvent);
            }

            if ($status === ShipmentStatus::Unknown) {
                return null;
            }

            $clearsManualCancel = $status->isSettled() && $lockedShipment->manual_cancel_required_at !== null;
            $lockedShipment->update(['status' => $status] + ($clearsManualCancel ? ['manual_cancel_required_at' => null] : []));

            return $lockedShipment;
        });
    }

    private function announceShipmentStatus(CourierShipment $shipment): void
    {
        if ($shipment->superseded_at === null) {
            ShipmentStatusUpdated::dispatch($shipment->consignment_id, $this->statusOf($shipment), $shipment->host_order_reference);
        }
    }

    private function driverForShipment(CourierShipment $shipment): ?CourierProvider
    {
        try {
            return $this->providers->forOwner($shipment->owner())->driver($shipment->provider);
        } catch (CourierException $exception) {
            Log::warning('Courier status sync could not resolve the shipment provider', ['consignment_id' => $shipment->consignment_id, 'provider' => $shipment->provider, 'error' => $exception->getMessage()]);

            return null;
        }
    }

    public function supportsTracking(string $provider, ?CourierOwner $owner = null): bool
    {
        $providers = $this->providers;

        if ($owner !== null) {
            $providers = $this->providers->forOwner($owner);
        }

        return $providers->isProviderEnabled($provider)
            && $providers->driver($provider) instanceof TracksOrders;
    }

    public function estimate(QuoteData $quote, string $provider): ?QuoteResult
    {
        if (! $this->providers->isProviderEnabled($provider)) {
            throw new CourierException('The selected courier provider is not enabled.');
        }

        $driver = $this->providers->driver($provider);

        if ($driver instanceof CalculatesPrice) {
            return $driver->calculatePrice($quote);
        }

        if ($driver instanceof EstimatesDeliveryCharge) {
            return $driver->getDeliveryCharges($quote);
        }

        return null;
    }

    public function handleWebhook(string $provider, Request $request, ?CourierOwner $owner = null): ?WebhookEvent
    {
        if ($owner === null) {
            $owner = CourierOwner::platform();
        }
        $driver = $this->providers->forOwner($owner)->driver($provider);

        if (! $driver instanceof HandlesWebhooks) {
            throw UnsupportedCourierOperationException::for($provider, 'handle webhooks');
        }

        $verified = $driver->verifyWebhook($request);

        CourierWebhookLog::create([
            'provider' => $provider,
            'verified' => $verified,
            'headers' => $this->secretRedactor->redactHeaders(headers: $request->headers->all()),
            'payload' => $this->secretRedactor->redactFields(fields: $request->all()),
        ]);

        if (! $verified) {
            return null;
        }

        if ($driver instanceof HandlesBatchWebhooks) {
            $events = $driver->parseWebhookEvents($request);

            foreach ($events as $event) {
                $this->applyWebhookEvent($provider, $event, $owner);
            }

            return $events[0] ?? null;
        }

        return $this->applyWebhookEvent($provider, $driver->parseWebhook($request), $owner);
    }

    public function redactStoredWebhookSecrets(): int
    {
        $redactedCount = 0;

        CourierWebhookLog::query()->select(['id', 'headers', 'payload'])->chunkById(count: self::REDACTION_CHUNK_SIZE, callback: function (Collection $logs) use (&$redactedCount): void {
            foreach ($logs as $log) {
                $log->headers = is_array($log->headers) ? $this->secretRedactor->redactHeaders(headers: $log->headers) : $log->headers;
                $log->payload = is_array($log->payload) ? $this->secretRedactor->redactFields(fields: $log->payload) : $log->payload;
                $redactedCount += $this->saveRedactedRow(row: $log);
            }
        });

        CourierTrackingEvent::query()->select(['id', 'payload'])->chunkById(count: self::REDACTION_CHUNK_SIZE, callback: function (Collection $trackingEvents) use (&$redactedCount): void {
            foreach ($trackingEvents as $trackingEvent) {
                $trackingEvent->payload = is_array($trackingEvent->payload) ? $this->secretRedactor->redactFields(fields: $trackingEvent->payload) : $trackingEvent->payload;
                $redactedCount += $this->saveRedactedRow(row: $trackingEvent);
            }
        });

        return $redactedCount;
    }

    private function saveRedactedRow(Model $row): int
    {
        if (! $row->isDirty()) {
            return 0;
        }

        $row->timestamps = false;
        $row->saveQuietly();

        return 1;
    }

    private function applyWebhookEvent(string $provider, WebhookEvent $event, CourierOwner $owner): WebhookEvent
    {
        $shipment = $event->consignmentId === '' ? null : $this->latestShipmentForConsignment(
            CourierShipment::query()->forOwner($owner)->forConsignment($provider, $event->consignmentId),
        );

        if ($shipment === null && $event->previousConsignmentId !== null && $event->consignmentId !== '') {
            $shipment = $this->rebindReplacedConsignment(provider: $provider, owner: $owner, previousConsignmentId: $event->previousConsignmentId, consignmentId: $event->consignmentId);
        }

        if ($shipment === null) {
            Log::notice('Courier webhook names no shipment of this provider', ['provider' => $provider, 'owner' => $owner->routeKey(), 'consignment_id' => $event->consignmentId]);

            return $event;
        }

        if ($event->isCodSettlement) {
            $this->recordCodRemittance(
                consignmentId: $shipment->consignment_id,
                amount: (float) $shipment->cod_amount,
                remittedAt: rescue(fn (): string => Carbon::parse((string) $event->occurredAt)->toDateTimeString(), null, false),
                viewer: $shipment->owner(),
            );
        }

        $movedShipment = $this->moveShipmentStatus(shipment: $shipment, status: $event->status, trackingEvent: [
            'status' => $event->status,
            'occurred_at' => $event->occurredAt,
            'payload' => $this->secretRedactor->redactFields(fields: $event->raw),
        ]);

        if ($movedShipment !== null) {
            $this->announceShipmentStatus(shipment: $movedShipment);
        }

        return $event;
    }

    private function rebindReplacedConsignment(string $provider, CourierOwner $owner, string $previousConsignmentId, string $consignmentId): ?CourierShipment
    {
        $shipment = CourierShipment::query()->forOwner($owner)->forConsignment($provider, $previousConsignmentId)->active()->latest()->first();

        $shipment?->update(['consignment_id' => $consignmentId] + ($shipment->tracking_code === $previousConsignmentId ? ['tracking_code' => $consignmentId] : []));

        return $shipment;
    }

    public function track(string $consignmentId, ?CourierOwner $viewer = null): array
    {
        [$driver, $shipment] = $this->resolveForConsignment($consignmentId, $viewer);

        if ($shipment === null) {
            throw new CourierException('No shipment was found for this consignment.');
        }

        if (! $driver instanceof TracksOrders) {
            throw UnsupportedCourierOperationException::for($driver->getName(), 'track orders');
        }

        return $driver->trackOrder($consignmentId);
    }

    public function cancel(string $consignmentId): ShipmentResult
    {
        [$driver, $shipment] = $this->resolveForConsignment($consignmentId);

        if (! $driver instanceof CancelsOrders) {
            throw UnsupportedCourierOperationException::for($driver->getName(), 'cancel orders');
        }

        $result = $driver->cancelOrder($consignmentId);
        $shipment?->update(['status' => $result->status] + ($shipment->manual_cancel_required_at !== null ? ['manual_cancel_required_at' => null] : []));

        return $result;
    }

    public function cancelForHostOrder(string $hostOrderReference): ?CourierShipment
    {
        $shipment = $this->shipmentFor($hostOrderReference);

        if ($shipment === null || $this->statusOf($shipment)->isSettled()) {
            return null;
        }

        $driver = $this->driverForShipment($shipment);

        if (! $driver instanceof CancelsOrders) {
            return $this->requireManualCancel(shipment: $shipment, reason: 'the courier offers no cancel API');
        }

        try {
            $result = $driver->cancelOrder($shipment->consignment_id);
        } catch (Throwable $exception) {
            return $this->requireManualCancel(shipment: $shipment, reason: $exception->getMessage());
        }

        $shipment->update(['status' => $result->status] + ($shipment->manual_cancel_required_at !== null ? ['manual_cancel_required_at' => null] : []));

        return $shipment;
    }

    private function requireManualCancel(CourierShipment $shipment, string $reason): CourierShipment
    {
        Log::warning('Courier shipment of a cancelled order must be cancelled with the courier by hand', [
            'consignment_id' => $shipment->consignment_id,
            'provider' => $shipment->provider,
            'host_order_reference' => $shipment->host_order_reference,
            'reason' => $reason,
        ]);

        $shipment->update(['manual_cancel_required_at' => now()]);

        return $shipment;
    }

    public function updateShipment(string $consignmentId, OrderData $data): ShipmentResult
    {
        [$driver, $shipment] = $this->resolveForConsignment($consignmentId);

        if (! $driver instanceof UpdatesOrders) {
            throw UnsupportedCourierOperationException::for($driver->getName(), 'update orders');
        }

        $result = $driver->updateOrder($consignmentId, $data);
        $shipment?->update(['status' => $result->status, 'payload' => $result->raw]);

        return $result;
    }

    public function codCollection(string $consignmentId): CodInfo
    {
        [$driver] = $this->resolveForConsignment($consignmentId);

        if (! $driver instanceof CollectsCod) {
            throw UnsupportedCourierOperationException::for($driver->getName(), 'COD collection');
        }

        return $driver->getCodCollection($consignmentId);
    }

    public function recordCodRemittance(string $consignmentId, float $amount, ?string $remittedAt = null, ?CourierOwner $viewer = null): ?CourierShipment
    {
        $shipment = $this->readableShipment($consignmentId, $viewer);

        if ($shipment === null || $amount <= 0) {
            return null;
        }

        $remitted = DB::transaction(function () use ($shipment, $amount, $remittedAt): ?CourierShipment {
            $locked = CourierShipment::query()->whereKey($shipment->getKey())->lockForUpdate()->first();

            if ($locked === null || ! $this->isCodRemittanceDue($locked)) {
                return null;
            }

            $locked->update(['cod_remitted_amount' => $amount, 'cod_remitted_at' => $remittedAt ?? now()]);

            return $locked;
        });

        if ($remitted !== null) {
            ShipmentCodRemitted::dispatch(
                $remitted->consignment_id,
                (float) $remitted->cod_remitted_amount,
                Carbon::parse($remitted->cod_remitted_at)->toDateTimeString(),
                $remitted->host_order_reference,
                $remitted->business_module,
            );
        }

        return $remitted;
    }

    public function isCodRemittanceDue(CourierShipment $shipment): bool
    {
        return $shipment->superseded_at === null
            && $shipment->cod_remitted_at === null
            && (float) $shipment->cod_amount > 0
            && $this->statusOf($shipment) === ShipmentStatus::Delivered;
    }

    public function syncCodRemittances(): int
    {
        $recorded = 0;

        CourierShipment::query()
            ->active()
            ->whereNull('cod_remitted_at')
            ->where('cod_amount', '>', 0)
            ->where('status', ShipmentStatus::Delivered->value)
            ->orderBy('id')
            ->each(function (CourierShipment $shipment) use (&$recorded): void {
                $settlement = $this->settledCodCollection(shipment: $shipment);

                if ($settlement === null) {
                    return;
                }

                $remittedAt = rescue(fn (): string => Carbon::parse($settlement->settledAt)->toDateTimeString(), null, false);

                if ($this->recordCodRemittance(consignmentId: $shipment->consignment_id, amount: $settlement->collectedAmount, remittedAt: $remittedAt, viewer: $shipment->owner()) !== null) {
                    $recorded++;
                }
            });

        return $recorded;
    }

    private function settledCodCollection(CourierShipment $shipment): ?CodInfo
    {
        try {
            $driver = $this->providers->forOwner($shipment->owner())->driver($shipment->provider);

            if (! $driver instanceof CollectsCod) {
                return null;
            }

            $collection = $driver->getCodCollection($shipment->consignment_id);
        } catch (CourierException|ConnectionException|RequestException $exception) {
            Log::warning('Courier COD settlement lookup failed', ['consignment_id' => $shipment->consignment_id, 'provider' => $shipment->provider, 'error' => $exception->getMessage()]);

            return null;
        }

        return $collection->settledAt !== null && $collection->collectedAmount > 0 ? $collection : null;
    }

    private function latestShipmentForConsignment($query): ?CourierShipment
    {
        return (clone $query)->active()->latest()->first() ?? $query->latest()->first();
    }

    private function resolveForConsignment(string $consignmentId, ?CourierOwner $viewer = null): array
    {
        $shipment = $this->readableShipment($consignmentId, $viewer);

        $providers = $this->providers;

        if ($shipment !== null) {
            $providers = $this->providers->forOwner($shipment->owner());
        }

        return [$providers->driver($shipment?->provider), $shipment];
    }

    private function readableShipment(string $consignmentId, ?CourierOwner $viewer): ?CourierShipment
    {
        $query = CourierShipment::query()->where('consignment_id', $consignmentId);

        if ($viewer === null) {
            return $this->latestShipmentForConsignment($query);
        }

        $ownShipment = $this->latestShipmentForConsignment((clone $query)->forOwner($viewer));

        if ($ownShipment !== null) {
            return $ownShipment;
        }

        return $this->latestReadableShipment((clone $query)->active(), $viewer)
            ?? $this->latestReadableShipment($query, $viewer);
    }

    private function latestReadableShipment(Builder $query, CourierOwner $viewer): ?CourierShipment
    {
        foreach ($query->latest()->get() as $shipment) {
            $isReadable = $this->shipmentAccess->allowsRead(
                $viewer,
                $shipment->owner(),
                $shipment->host_order_reference,
            );

            if ($isReadable) {
                return $shipment;
            }
        }

        return null;
    }
}

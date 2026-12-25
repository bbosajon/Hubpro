<?php

namespace App\Jobs;

use App\Services\Cache\AppCache;
use App\Services\New\ErpApiTokenService;
use App\Services\New\ErpWebhookDeliveryService;
use App\Traits\DispatchesErpWebhooks;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class DispatchErpWebhookJob implements ShouldQueue
{
    use Dispatchable, DispatchesErpWebhooks, InteractsWithQueue, Queueable;

    public const QUEUE = 'low';

    private const DELIVERY_LOCK_SECONDS = 180;

    private const DELIVERY_LOCK_HELD_RELEASE_SECONDS = 30;

    public int $tries = 5;

    public int $timeout = 120;

    public ?int $tokenId = null;

    public ?string $event = null;

    public ?array $payload = null;

    public ?string $modelType = null;

    public ?int $modelId = null;

    public ?string $idempotencyKey = null;

    public function __construct(
        ?int $tokenId = null,
        ?string $event = null,
        ?array $payload = null,
        ?string $modelType = null,
        ?int $modelId = null,
        ?string $idempotencyKey = null,
    ) {
        $this->tokenId = $tokenId;
        $this->event = $event;
        $this->payload = $payload;
        $this->modelType = $modelType;
        $this->modelId = $modelId;
        $this->idempotencyKey = $idempotencyKey;
        $this->onQueue(self::QUEUE);
    }

    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    public function handle(ErpApiTokenService $tokenService, ErpWebhookDeliveryService $deliveryService): void
    {
        if ($this->tokenId === null) {
            $this->fanOutLegacyPayload();

            return;
        }

        $isDeliveryAttempted = AppCache::lock(
            key: 'erp-webhook-delivery:'.$this->tokenId.':'.$this->idempotencyKey,
            seconds: self::DELIVERY_LOCK_SECONDS,
            callback: function () use ($tokenService, $deliveryService): bool {
                $this->deliverToSubscriber(tokenService: $tokenService, deliveryService: $deliveryService);

                return true;
            },
        );

        if ($isDeliveryAttempted !== true) {
            $this->release(delay: self::DELIVERY_LOCK_HELD_RELEASE_SECONDS);
        }
    }

    private function deliverToSubscriber(ErpApiTokenService $tokenService, ErpWebhookDeliveryService $deliveryService): void
    {
        $alreadyDelivered = $deliveryService->exists(params: [
            'erp_api_token_id' => $this->tokenId,
            'idempotency_key' => $this->idempotencyKey,
            'status' => ErpWebhookDeliveryService::STATUS_DELIVERED,
        ]);

        $token = $alreadyDelivered ? null : $tokenService->find(id: $this->tokenId);

        if ($token === null || ! $token->is_active || $token->webhook_url === null) {
            return;
        }

        $secret = $token->decryptedSecret();

        if (! $secret) {
            Log::warning('ERP webhook skipped: secret not recoverable', [
                'token_id' => $token->id,
                'event' => $this->event,
            ]);

            return;
        }

        $rawBody = json_encode(
            ['event' => $this->event, 'data' => $this->payload],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        $response = Http::connectTimeout(5)
            ->timeout(15)
            ->withHeaders([
                'X-Webhook-Key' => $token->api_key,
                'X-Webhook-Signature' => 'sha256='.hash_hmac('sha256', $rawBody, hash('sha256', $secret)),
                'X-Webhook-Event' => $this->event,
                'Idempotency-Key' => $this->idempotencyKey,
            ])
            ->withBody($rawBody, 'application/json')
            ->post($token->webhook_url);

        if ($response->clientError()) {
            Log::warning('ERP webhook rejected by subscriber', [
                'token_id' => $token->id,
                'event' => $this->event,
                'status' => $response->status(),
            ]);

            $this->recordFailure(deliveryService: $deliveryService, httpStatus: $response->status(), error: 'Rejected by subscriber');

            return;
        }

        $response->throw();

        $deliveryService->recordDelivered(
            tokenId: $this->tokenId,
            idempotencyKey: $this->idempotencyKey,
            event: $this->event,
            modelType: $this->modelType,
            modelId: $this->modelId,
            attempts: $this->attempts(),
            httpStatus: $response->status(),
        );

        $tokenService->update(id: $this->tokenId, data: ['webhook_last_dispatched_at' => now()]);
    }

    public function failed(Throwable $exception): void
    {
        if ($this->tokenId === null) {
            return;
        }

        Log::error('ERP webhook permanently failed after retries', [
            'token_id' => $this->tokenId,
            'event' => $this->event,
            'message' => $exception->getMessage(),
        ]);

        $this->recordFailure(
            deliveryService: app(ErpWebhookDeliveryService::class),
            httpStatus: $exception instanceof RequestException ? $exception->response->status() : null,
            error: $exception->getMessage(),
        );
    }

    private function fanOutLegacyPayload(): void
    {
        $payload = $this->payload ?? [];

        if ($this->event === null || $payload === []) {
            return;
        }

        $this->dispatchErpWebhook(event: $this->event, payloadResolver: fn (): array => $payload);
    }

    private function recordFailure(ErpWebhookDeliveryService $deliveryService, ?int $httpStatus, ?string $error): void
    {
        $deliveryService->recordFailed(
            tokenId: $this->tokenId,
            idempotencyKey: $this->idempotencyKey,
            event: $this->event,
            modelType: $this->modelType,
            modelId: $this->modelId,
            attempts: $this->attempts(),
            httpStatus: $httpStatus,
            error: $error,
        );
    }
}

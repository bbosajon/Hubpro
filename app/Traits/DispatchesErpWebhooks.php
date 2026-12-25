<?php

namespace App\Traits;

use App\Jobs\DispatchErpWebhookJob;
use App\Services\New\ErpApiTokenService;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

trait DispatchesErpWebhooks
{
    protected function dispatchErpWebhook(string $event, callable $payloadResolver, ?CarbonInterface $changedAt = null): void
    {
        $tokens = app(ErpApiTokenService::class)
            ->getList(dataLimit: 'all', filters: ['is_active' => true])
            ->filter(fn ($token) => $token->webhook_url !== null);

        if ($tokens->isEmpty()) {
            return;
        }

        $payload = $payloadResolver();
        $modelId = (int) ($payload['id'] ?? 0);
        $payloadHash = sha1(json_encode($payload));
        $idempotencyKey = $changedAt === null
            ? $event.':'.$modelId.':'.$payloadHash
            : $event.':'.$modelId.':'.$changedAt->format('U').':'.$payloadHash;

        foreach ($tokens as $token) {
            DispatchErpWebhookJob::dispatch(
                tokenId: (int) $token->id,
                event: $event,
                payload: $payload,
                modelType: Str::before($event, '.'),
                modelId: $modelId,
                idempotencyKey: $idempotencyKey,
            );
        }
    }
}

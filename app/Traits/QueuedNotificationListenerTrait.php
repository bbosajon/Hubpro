<?php

namespace App\Traits;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

trait QueuedNotificationListenerTrait
{
    public int $tries = 3;

    public array $backoff = [10, 30, 60];

    public int $timeout = 120;

    private const DELIVERED_RECIPIENT_TTL_SECONDS = 3600;

    public function failed(object $event, Throwable $exception): void
    {
        Log::error('Queued listener failed', [
            'listener' => static::class,
            'event' => $event::class,
            'recipient_type' => $this->findFailedEventValue(event: $event, paths: ['type', 'notification.type', 'data.userType']),
            'order_id' => $this->findFailedEventValue(event: $event, paths: ['order.id', 'notification.order.id', 'data.orderId', 'orderId']),
            'exception' => $exception::class,
            'error' => $this->redactedFailureMessage(message: $exception->getMessage()),
        ]);
    }

    protected function deliverToEachRecipient(?Job $job, array $deliveries): void
    {
        $firstFailure = null;

        foreach ($deliveries as $recipient => $deliver) {
            $deliveredKey = $this->deliveredRecipientKey(job: $job, recipient: (string) $recipient);

            if ($deliveredKey !== null && Cache::has($deliveredKey)) {
                continue;
            }

            try {
                $deliver();
            } catch (Throwable $exception) {
                $firstFailure ??= $exception;

                continue;
            }

            if ($deliveredKey !== null) {
                Cache::put($deliveredKey, true, self::DELIVERED_RECIPIENT_TTL_SECONDS);
            }
        }

        if ($firstFailure !== null) {
            throw $firstFailure;
        }
    }

    private function deliveredRecipientKey(?Job $job, string $recipient): ?string
    {
        $jobId = $job?->uuid();

        return blank($jobId) ? null : 'queued-listener-delivered:'.$jobId.':'.$recipient;
    }

    private function redactedFailureMessage(string $message): string
    {
        return (string) preg_replace(
            ['/[^\s@<>"\'()\[\],;:]+@[^\s@<>"\'()\[\],;:]+/', '/\+?\d[\d\s().-]{5,}\d/'],
            ['[email]', '[number]'],
            $message,
        );
    }

    private function findFailedEventValue(object $event, array $paths): int|string|null
    {
        foreach ($paths as $path) {
            $value = data_get($event, $path);

            if (is_int($value) || (is_string($value) && $value !== '')) {
                return $value;
            }
        }

        return null;
    }
}

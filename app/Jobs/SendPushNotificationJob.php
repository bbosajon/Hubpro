<?php

namespace App\Jobs;

use App\Traits\PushNotificationTrait;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendPushNotificationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, PushNotificationTrait, Queueable, SerializesModels;

    public const QUEUE_DEFAULT = 'default';

    public int $tries = 3;

    public array $backoff = [10, 60];

    public int $timeout = 120;

    private function __construct(
        public readonly ?string $token,
        public readonly ?string $topic,
        public readonly array $payload,
    ) {}

    public static function toDevice(string $token, array $payload, string $queue = self::QUEUE_DEFAULT): void
    {
        self::dispatch(token: $token, topic: null, payload: $payload)->onQueue($queue)->afterCommit();
    }

    public static function toTopic(string $topic, array $payload, string $queue = self::QUEUE_DEFAULT): void
    {
        self::dispatch(token: null, topic: $topic, payload: $payload)->onQueue($queue)->afterCommit();
    }

    public static function sendToDeviceNow(string $token, array $payload): bool
    {
        $job = new self(token: $token, topic: null, payload: $payload);

        try {
            $job->handle();
        } catch (Throwable $exception) {
            $job->failed(exception: $exception);

            return false;
        }

        return true;
    }

    public function handle(): void
    {
        if (filled($this->token)) {
            $this->sendPushNotificationToDeviceOrFail(fcmToken: $this->token, data: $this->payload);

            return;
        }

        if (filled($this->topic)) {
            $this->sendPushMessageOrFail(message: $this->topicMessage());
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Queued push notification failed', [
            'job' => static::class,
            'target' => filled($this->token) ? 'device' : 'topic',
            'topic' => $this->topic,
            'type' => $this->payload['type'] ?? null,
            'message_key' => $this->payload['message_key'] ?? null,
            'exception' => $exception::class,
            'error' => $this->redactedFailureMessage(message: $exception->getMessage()),
        ]);
    }

    private function redactedFailureMessage(string $message): string
    {
        $message = filled($this->token) ? str_replace($this->token, '[token]', $message) : $message;

        return (string) preg_replace(
            ['/[^\s@<>"\'()\[\],;:]+@[^\s@<>"\'()\[\],;:]+/', '/\+?\d[\d\s().-]{5,}\d/'],
            ['[email]', '[number]'],
            $message,
        );
    }

    private function topicMessage(): array
    {
        $title = (string) ($this->payload['title'] ?? '');
        $body = (string) ($this->payload['description'] ?? '');

        return [
            'message' => [
                'topic' => $this->topic,
                'data' => [
                    'title' => $title,
                    'body' => $body,
                    'image' => $this->payload['image'] ?? '',
                    'order_id' => (string) ($this->payload['order_id'] ?? ''),
                    'type' => (string) ($this->payload['type'] ?? ''),
                    'message_key' => (string) ($this->payload['message_key'] ?? ''),
                    'excluded_user_id' => (string) ($this->payload['excluded_user_id'] ?? ''),
                    'auction_id' => (string) ($this->payload['auction_id'] ?? ''),
                    'auction_slug' => (string) ($this->payload['auction_slug'] ?? ''),
                    'auction_product_name' => (string) ($this->payload['auction_product_name'] ?? ''),
                    'auction_product_thumbnail_full_url' => (string) ($this->payload['auction_product_thumbnail_full_url'] ?? ''),
                    'business_module' => (string) ($this->payload['business_module'] ?? ''),
                    'is_read' => '0',
                ],
                'notification' => [
                    'title' => $title,
                    'body' => $body,
                ],
                'android' => [
                    'priority' => 'high',
                ],
                'webpush' => [
                    'headers' => [
                        'Urgency' => 'high',
                    ],
                ],
                'apns' => [
                    'headers' => [
                        'apns-priority' => '10',
                    ],
                    'payload' => [
                        'aps' => [
                            'sound' => 'default',
                        ],
                    ],
                ],
            ],
        ];
    }
}

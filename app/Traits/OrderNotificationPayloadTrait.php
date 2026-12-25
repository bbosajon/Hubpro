<?php

namespace App\Traits;

use Illuminate\Support\Arr;

trait OrderNotificationPayloadTrait
{
    public ?int $orderId = null;

    public function orderId(): ?int
    {
        return $this->orderId
            ?? $this->findOrderIdIn(values: $this->notification === null ? [] : (array) $this->notification)
            ?? $this->findOrderIdIn(values: $this->data ?? []);
    }

    private function storeOrderPayload(?object $notification, ?array $data): void
    {
        $notificationValues = $notification === null ? null : (array) $notification;

        $this->orderId = $this->findOrderIdIn(values: $notificationValues ?? []) ?? $this->findOrderIdIn(values: $data ?? []);
        $this->notification = $notificationValues === null ? null : (object) Arr::except($notificationValues, ['order', 'orderId']);
        $this->data = $data === null ? null : Arr::except($data, ['order']);
    }

    private function findOrderIdIn(array $values): ?int
    {
        $orderId = $values['orderId'] ?? data_get($values['order'] ?? null, 'id');

        return is_numeric($orderId) ? (int) $orderId : null;
    }
}

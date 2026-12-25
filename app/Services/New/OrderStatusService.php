<?php

namespace App\Services\New;

use App\Enums\OrderActor;
use App\Events\OrderDeliveredEvent;
use App\Events\OrderStatusChangedEvent;
use App\Events\OrderStatusChangingEvent;
use App\Exceptions\InsufficientStockException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class OrderStatusService extends OrderService
{
    public const REASON_ORDER_NOT_FOUND = 'order_not_found';

    public const REASON_INSUFFICIENT_STOCK = 'insufficient_stock';

    public const REASON_NOT_CANCELLABLE = 'not_cancellable';

    private const SELLER_NOTIFIED_STATUSES = [
        OrderService::STATUS_CANCELED,
        OrderService::STATUS_DELIVERED,
    ];

    private const DELIVERY_MAN_NOTIFIED_STATUSES = [
        OrderService::STATUS_CANCELED,
    ];

    public function changeStatus(Model $order, string $orderStatus, string $actorType, int $actorId, ?string $cause = null, bool $allowStockShortage = false): ?string
    {
        try {
            ['blocker' => $blocker, 'notifications' => $notifications] = DB::transaction(
                fn (): array => $this->applyLockedStatusChange(order: $order, orderStatus: $orderStatus, actorType: $actorType, actorId: $actorId, cause: $cause, allowStockShortage: $allowStockShortage),
            );
        } catch (InsufficientStockException) {
            return self::REASON_INSUFFICIENT_STOCK;
        }

        if ($blocker !== null) {
            return $blocker;
        }

        foreach ($notifications as [$key, $type]) {
            $this->dispatchStatusNotification(key: $key, type: $type, order: $order);
        }

        return null;
    }

    public function cancelByCustomer(Model $order, int $customerId): ?string
    {
        ['blocker' => $blocker, 'notifications' => $notifications] = DB::transaction(function () use ($order, $customerId): array {
            $lockedOrder = $this->lockForEditSettlement(id: $order['id']);

            if ($lockedOrder === null || ! $this->isCancellableByCustomer(order: $lockedOrder)) {
                return ['blocker' => self::REASON_NOT_CANCELLABLE, 'notifications' => []];
            }

            return ['blocker' => null, 'notifications' => $this->applyStatusChange(
                order: $lockedOrder,
                orderStatus: self::STATUS_CANCELED,
                actorType: OrderActor::CUSTOMER,
                actorId: $customerId,
                cause: null,
                allowStockShortage: false,
            )];
        });

        foreach ($notifications as [$key, $type]) {
            $this->dispatchStatusNotification(key: $key, type: $type, order: $order);
        }

        return $blocker;
    }

    /** @return array{blocker: ?string, notifications: array<int, array{0: string, 1: string}>} */
    private function applyLockedStatusChange(Model $order, string $orderStatus, string $actorType, int $actorId, ?string $cause, bool $allowStockShortage): array
    {
        $lockedOrder = $this->lockForEditSettlement(id: $order['id']);

        if ($lockedOrder === null || ($actorType === OrderActor::DELIVERY_MAN && (int) $lockedOrder['delivery_man_id'] !== $actorId)) {
            return ['blocker' => self::REASON_ORDER_NOT_FOUND, 'notifications' => []];
        }

        if ($actorType === OrderActor::DELIVERY_MAN && $this->isClosedWithoutDelivery(order: $lockedOrder)) {
            return ['blocker' => self::REASON_ORDER_CLOSED, 'notifications' => []];
        }

        if ($actorType === OrderActor::VENDOR) {
            $vendorBlocker = $this->getVendorStatusChangeBlocker(order: $lockedOrder, orderStatus: $orderStatus, sellerId: $actorId);

            if ($vendorBlocker !== null) {
                return ['blocker' => $vendorBlocker, 'notifications' => []];
            }
        }

        if ($orderStatus === self::STATUS_DELIVERED && ($this->isAlreadyDelivered(order: $lockedOrder) || $this->isOrderSettled(order: $lockedOrder))) {
            return ['blocker' => self::REASON_ALREADY_DELIVERED, 'notifications' => []];
        }

        return ['blocker' => null, 'notifications' => $this->applyStatusChange(
            order: $lockedOrder,
            orderStatus: $orderStatus,
            actorType: $actorType,
            actorId: $actorId,
            cause: $cause,
            allowStockShortage: $allowStockShortage,
        )];
    }

    private function getVendorStatusChangeBlocker(Model $order, string $orderStatus, int $sellerId): ?string
    {
        return match (true) {
            $order['order_status'] === $orderStatus => null,
            $this->isClosedWithoutDelivery(order: $order) => self::REASON_ORDER_CLOSED,
            $this->isAlreadyDelivered(order: $order) => self::REASON_ALREADY_DELIVERED,
            $this->isStatusReservedForShippingOwner(order: $order, orderStatus: $orderStatus, sellerId: $sellerId) => self::REASON_SHIPPING_NOT_OWNED,
            default => null,
        };
    }

    private function isOrderSettled(Model $order): bool
    {
        return $order->orderTransaction()->where('status', OrderTransactionService::STATUS_DISBURSE)->exists();
    }

    /** @return array<int, array{0: string, 1: string}> */
    private function applyStatusChange(Model $order, string $orderStatus, string $actorType, int $actorId, ?string $cause, bool $allowStockShortage): array
    {
        if ($order['order_status'] === $orderStatus) {
            return [];
        }

        $isDelivered = $orderStatus === self::STATUS_DELIVERED;
        $historyUserType = OrderActor::HISTORY_USER_TYPES[$actorType];

        event(new OrderStatusChangingEvent(order: $order, orderStatus: $orderStatus, actorType: $actorType, allowStockShortage: $allowStockShortage));

        $updatedOrder = $this->update(
            id: $order['id'],
            data: ['order_status' => $orderStatus]
                + ($actorType === OrderActor::DELIVERY_MAN ? ['cause' => $orderStatus === self::STATUS_CANCELED ? $cause : null] : [])
                + ($isDelivered ? ['payment_status' => self::PAYMENT_STATUS_PAID, 'is_pause' => 0] : []),
        );

        event(new OrderStatusChangedEvent(
            order: $updatedOrder,
            orderStatus: $orderStatus,
            historyUserType: $historyUserType,
            actorId: $actorId,
            cause: $cause,
        ));

        $notifiesPromoter = $isDelivered && $this->dispatchDeliveredEffects(
            order: $updatedOrder,
            historyUserType: $historyUserType,
            actorId: $actorId,
            actorType: $actorType,
        );

        return $this->getStatusChangeNotifications(order: $updatedOrder, orderStatus: $orderStatus, notifiesPromoter: $notifiesPromoter);
    }

    private function dispatchDeliveredEffects(Model $order, string $historyUserType, int $actorId, string $actorType): bool
    {
        $deliveredEvent = new OrderDeliveredEvent(
            order: $order,
            historyUserType: $historyUserType,
            actorId: $actorId,
            receivedBy: OrderActor::WALLET_RECEIVED_BY[$actorType],
        );

        event($deliveredEvent);

        return $deliveredEvent->notifiesPromoter;
    }

    /** @return array<int, array{0: string, 1: string}> */
    private function getStatusChangeNotifications(Model $order, string $orderStatus, bool $notifiesPromoter): array
    {
        $notifications = [[$orderStatus, self::NOTIFICATION_TYPE_CUSTOMER]];

        if (in_array($orderStatus, self::DELIVERY_MAN_NOTIFIED_STATUSES, true)) {
            $notifications[] = [$orderStatus, self::NOTIFICATION_TYPE_DELIVERY_MAN];
        }

        if ($order['seller_is'] == self::SELLER_IS_SELLER && in_array($orderStatus, self::SELLER_NOTIFIED_STATUSES, true)) {
            $notifications[] = [$orderStatus, self::NOTIFICATION_TYPE_SELLER];
        }

        if ($notifiesPromoter) {
            $notifications[] = [self::NOTIFICATION_REFERRED_CUSTOMER_ORDER_DELIVERED, self::NOTIFICATION_TYPE_PROMOTER];
        }

        return $notifications;
    }
}

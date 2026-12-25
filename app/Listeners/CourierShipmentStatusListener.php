<?php

namespace App\Listeners;

use App\Enums\OrderActor;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\OrderService;
use App\Services\New\OrderStatusHistoryService;
use App\Services\New\OrderStatusService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Courier\app\Events\ShipmentStatusUpdated;
use Modules\Courier\app\ValueObjects\CourierOwner;

class CourierShipmentStatusListener
{
    protected const ACTOR_ID = 0;

    private const ACTOR_TYPE = 'admin';

    private const FEE_CHARGING_STATUSES = [OrderService::STATUS_DELIVERED, OrderService::STATUS_RETURNED];

    private const FINALIZED = [OrderService::STATUS_DELIVERED, OrderService::STATUS_CANCELED, OrderService::STATUS_RETURNED, OrderService::STATUS_FAILED];

    private const PROGRESSION = [OrderService::STATUS_PENDING, OrderService::STATUS_CONFIRMED, OrderService::STATUS_PROCESSING, OrderService::STATUS_OUT_FOR_DELIVERY];

    public function __construct(
        private readonly OrderService $orderService,
        private readonly OrderStatusHistoryService $orderStatusHistoryService,
        private readonly LedgerPostingService $ledgerPostingService,
        private readonly OrderStatusService $orderStatusService,
    ) {}

    public function handle(ShipmentStatusUpdated $event): void
    {
        $orderStatus = $event->hostOrderReference === null ? null : $this->mapToOrderStatus(shipmentStatus: $event->status->value);
        $order = $orderStatus === null ? null : $this->orderService->findBy(params: ['id' => $event->hostOrderReference], relations: ['customer', 'seller.shop', 'deliveryMan', 'latestEditHistory']);

        if ($order === null || ! $this->shipmentBelongsToOrderSeller(order: $order, consignmentId: $event->consignmentId) || ! $this->canMoveOrderTo(currentStatus: (string) $order['order_status'], orderStatus: $orderStatus)) {
            return;
        }

        $cause = 'courier:'.$event->consignmentId;

        if (in_array($orderStatus, self::FEE_CHARGING_STATUSES, true)) {
            $this->recordCourierFee(order: $order, consignmentId: $event->consignmentId);
        }

        if (in_array($orderStatus, self::FINALIZED, true)) {
            $this->reportUnfinalizedOrder(order: $order, orderStatus: $orderStatus, blocker: $this->finalizeOrder(order: $order, orderStatus: $orderStatus, cause: $cause));

            return;
        }

        $this->advanceOrderStatus(orderId: $order['id'], orderStatus: $orderStatus, cause: $cause);
    }

    private function advanceOrderStatus(int|string $orderId, string $orderStatus, string $cause): void
    {
        DB::transaction(function () use ($orderId, $orderStatus, $cause): void {
            $lockedOrder = $this->orderService->lockForStatusChange(id: $orderId);

            if ($lockedOrder === null || ! $this->canMoveOrderTo(currentStatus: (string) $lockedOrder['order_status'], orderStatus: $orderStatus)) {
                return;
            }

            $this->orderService->update(id: $orderId, data: ['order_status' => $orderStatus]);
            $this->orderStatusHistoryService->create(data: [
                'order_id' => $orderId,
                'user_id' => self::ACTOR_ID,
                'user_type' => self::ACTOR_TYPE,
                'status' => $orderStatus,
                'cause' => $cause,
            ]);
        });
    }

    private function canMoveOrderTo(string $currentStatus, string $orderStatus): bool
    {
        return $currentStatus !== $orderStatus
            && ! in_array($currentStatus, self::FINALIZED, true)
            && ! $this->movesBackwards(currentStatus: $currentStatus, orderStatus: $orderStatus);
    }

    protected function finalizeOrder(Model $order, string $orderStatus, string $cause): ?string
    {
        return $this->orderService->getStatusChangeBlocker(order: $order, orderStatus: $orderStatus, guardSet: OrderService::STATUS_CHANGE_GUARDS_ADMIN)
            ?? $this->orderStatusService->changeStatus(order: $order, orderStatus: $orderStatus, actorType: OrderActor::ADMIN, actorId: self::ACTOR_ID, cause: $cause, allowStockShortage: true);
    }

    private function reportUnfinalizedOrder(Model $order, string $orderStatus, ?string $blocker): void
    {
        if ($blocker === null) {
            return;
        }

        Log::notice('Courier reported a final status the order cannot take yet', ['order_id' => $order['id'], 'order_status' => $orderStatus, 'blocker' => $blocker]);
    }

    private function shipmentBelongsToOrderSeller(Model $order, string $consignmentId): bool
    {
        $shipment = deliveryPartnerShipmentDetails(orderId: $order['id']);

        if ($shipment === null || $shipment['consignment_id'] !== $consignmentId) {
            return false;
        }

        if ($shipment['owner_type'] === CourierOwner::TYPE_PLATFORM) {
            return $order['seller_is'] === 'admin' || $order['shipping_responsibility'] === 'inhouse_shipping';
        }

        return $order['seller_is'] === 'seller'
            && (int) $order['seller_id'] === $shipment['owner_id']
            && $order['shipping_responsibility'] === 'sellerwise_shipping';
    }

    private function recordCourierFee(Model $order, string $consignmentId): void
    {
        $shipment = deliveryPartnerShipmentDetails(orderId: $order['id']);

        if ($shipment === null || (float) ($shipment['delivery_fee'] ?? 0) <= 0) {
            return;
        }

        $this->ledgerPostingService->postCourierFeeCharged(shipment: [
            'order_id' => $order['id'],
            'consignment_id' => $consignmentId,
            'delivery_fee' => (string) $shipment['delivery_fee'],
            'business_module' => $order['business_module'],
            'charged_at' => (string) now(),
        ]);
    }

    private function movesBackwards(string $currentStatus, string $orderStatus): bool
    {
        $currentStep = array_search($currentStatus, self::PROGRESSION, true);
        $nextStep = array_search($orderStatus, self::PROGRESSION, true);

        return $currentStep !== false && $nextStep !== false && $nextStep < $currentStep;
    }

    private function mapToOrderStatus(string $shipmentStatus): ?string
    {
        return match ($shipmentStatus) {
            'pickup_requested', 'picked_up', 'at_hub', 'in_transit' => OrderService::STATUS_PROCESSING,
            'out_for_delivery' => OrderService::STATUS_OUT_FOR_DELIVERY,
            'delivered' => OrderService::STATUS_DELIVERED,
            'returned' => OrderService::STATUS_RETURNED,
            'cancelled' => OrderService::STATUS_CANCELED,
            'failed' => OrderService::STATUS_FAILED,
            default => null,
        };
    }
}

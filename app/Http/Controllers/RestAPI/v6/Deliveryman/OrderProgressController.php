<?php

namespace App\Http\Controllers\RestAPI\v6\Deliveryman;

use App\Enums\OrderActor;
use App\Http\Controllers\RestAPI\v6\BaseApiController;
use App\Http\Requests\Deliveryman\Order\ExpectedDeliveryUpdateRequest;
use App\Http\Requests\Deliveryman\Order\PauseUpdateRequest;
use App\Http\Requests\Deliveryman\Order\PaymentStatusUpdateRequest;
use App\Http\Requests\Deliveryman\Order\StatusUpdateRequest;
use App\Services\New\OrderEditHistoryService;
use App\Services\New\OrderExpectedDeliveryHistoryService;
use App\Services\New\OrderService;
use App\Services\New\OrderStatusHistoryService;
use App\Services\New\OrderStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\ApiPlayground\app\Attributes\ApiDoc;

class OrderProgressController extends BaseApiController
{
    private const STATUS_CHANGE_RELATIONS = ['customer', 'seller.shop', 'deliveryMan', 'latestEditHistory'];

    private const LOCK_RELATIONS = ['latestEditHistory'];

    private const OUTCOME_UPDATED = 'updated';

    private const OUTCOME_NOT_FOUND = 'not_found';

    private const OUTCOME_NOT_COLLECTABLE = 'not_collectable';

    public function __construct(
        private readonly OrderService $orderService,
        private readonly OrderEditHistoryService $orderEditHistoryService,
        private readonly OrderStatusService $orderStatusService,
        private readonly OrderExpectedDeliveryHistoryService $orderExpectedDeliveryHistoryService,
    ) {}

    #[ApiDoc(
        summary: 'Change the status of an assigned order',
        description: 'status is one of delivered, canceled, returned or out_for_delivery. While order delivery verification is on, delivered is refused until the customer code is verified. Delivering settles any edit due amount, credits the delivery man wallet, the seller wallet, loyalty points and referral earnings. cause is stored on the order only when canceling.',
        tag: 'Delivery-man Orders',
        status: [401, 403, 404, 422],
        guard: 'deliveryman',
    )]
    public function updateStatus(StatusUpdateRequest $request, string $id): JsonResponse
    {
        $deliverymanId = $this->deliverymanId($request);
        $status = $request['status'];
        $cause = $request['cause'];

        $order = $this->orderService->findForDeliveryman(id: (int) $id, deliverymanId: $deliverymanId, relations: self::STATUS_CHANGE_RELATIONS);

        if ($order === null) {
            return $this->orderNotFound();
        }

        if ($this->orderService->isAlreadyDelivered(order: $order)) {
            return $this->orderAlreadyDelivered();
        }

        if ($this->orderService->isClosedWithoutDelivery(order: $order)) {
            return $this->responseFormatter(config: config('response.order_status_not_changeable'));
        }

        if ($status === OrderService::STATUS_DELIVERED && $this->orderService->getDeliveryVerificationBlocker(order: $order) !== null) {
            return $this->responseFormatter(config: config('response.order_status_delivery_verification_pending'));
        }

        $settlementBlocker = $status === OrderService::STATUS_DELIVERED ? $this->orderService->getSettlementBlocker(order: $order, orderStatus: null) : null;

        if ($settlementBlocker !== null) {
            return $this->settlementBlocked(reason: $settlementBlocker);
        }

        $blocker = $this->orderStatusService->changeStatus(order: $order, orderStatus: $status, actorType: OrderActor::DELIVERY_MAN, actorId: $deliverymanId, cause: $cause);

        if ($blocker !== null) {
            return match ($blocker) {
                OrderStatusService::REASON_INSUFFICIENT_STOCK => $this->responseFormatter(config: config('response.order_status_insufficient_stock')),
                OrderService::REASON_ALREADY_DELIVERED => $this->orderAlreadyDelivered(),
                OrderService::REASON_ORDER_CLOSED => $this->responseFormatter(config: config('response.order_status_not_changeable')),
                default => $this->orderNotFound(),
            };
        }

        return $this->responseFormatter(config: config('response.order_status_updated'));
    }

    #[ApiDoc(
        summary: 'Reschedule an assigned order',
        description: 'Writes the expected delivery date and its history row, stores cause on the order and notifies the customer of the new date.',
        tag: 'Delivery-man Orders',
        status: [401, 403, 404, 422],
        guard: 'deliveryman',
    )]
    public function updateExpectedDelivery(ExpectedDeliveryUpdateRequest $request, string $id): JsonResponse
    {
        $deliverymanId = $this->deliverymanId($request);
        $order = $this->orderService->findForDeliveryman(id: (int) $id, deliverymanId: $deliverymanId, relations: ['deliveryMan']);

        if ($order === null) {
            return $this->orderNotFound();
        }

        if ($this->orderService->isAlreadyDelivered(order: $order)) {
            return $this->orderAlreadyDelivered();
        }

        DB::transaction(function () use ($order, $deliverymanId, $request): void {
            $this->orderExpectedDeliveryHistoryService->create(data: [
                'order_id' => $order->id,
                'user_id' => $deliverymanId,
                'user_type' => OrderStatusHistoryService::USER_TYPE_DELIVERY_MAN,
                'expected_delivery_date' => $request['expected_delivery_date'],
                'cause' => $request['cause'],
            ]);

            $this->orderService->updateWhere(params: ['id' => $order->id], data: ['expected_delivery_date' => $request['expected_delivery_date']]);

            $this->orderService->updateWhere(
                params: ['id' => $order->id, 'delivery_man_id' => $deliverymanId],
                data: ['cause' => $request['cause']],
            );
        });

        $this->orderService->dispatchStatusNotification(
            key: OrderService::NOTIFICATION_ORDER_RESCHEDULED,
            type: OrderService::NOTIFICATION_TYPE_DELIVERY_MAN,
            order: $this->orderService->findForDeliveryman(id: $order->id, deliverymanId: $deliverymanId, relations: ['deliveryMan']) ?? $order,
        );

        return $this->responseFormatter(config: config('response.order_expected_delivery_updated'));
    }

    #[ApiDoc(
        summary: 'Pause or resume an assigned order',
        description: 'is_pause is 1 to pause and 0 to resume; cause is stored on the order either way.',
        tag: 'Delivery-man Orders',
        status: [401, 403, 404, 422],
        guard: 'deliveryman',
    )]
    public function updatePause(PauseUpdateRequest $request, string $id): JsonResponse
    {
        $deliverymanId = $this->deliverymanId($request);
        $order = $this->orderService->findForDeliveryman(id: (int) $id, deliverymanId: $deliverymanId);

        if ($order === null) {
            return $this->orderNotFound();
        }

        if ($this->orderService->isAlreadyDelivered(order: $order)) {
            return $this->orderAlreadyDelivered();
        }

        $isPaused = (int) $request['is_pause'];

        $this->orderService->updateWhere(
            params: ['id' => $order->id, 'delivery_man_id' => $deliverymanId],
            data: ['is_pause' => $isPaused] + ($isPaused === 1 ? ['cause' => $request['cause']] : []),
        );

        return $this->responseFormatter(config: config('response.order_pause_status_updated'));
    }

    #[ApiDoc(
        summary: 'Settle the cash on delivery edit due of an assigned order',
        description: 'payment_status must be paid. The edit due amount is added to the order amount and the latest edit is marked paid by the delivery man. An order with no cash on delivery edit due answers 403; a cash on delivery order becomes paid when its status changes to delivered.',
        tag: 'Delivery-man Orders',
        status: [401, 403, 404, 422],
        guard: 'deliveryman',
    )]
    public function updatePaymentStatus(PaymentStatusUpdateRequest $request, string $id): JsonResponse
    {
        $deliverymanId = $this->deliverymanId($request);

        $outcome = DB::transaction(function () use ($id, $deliverymanId): string {
            $order = $this->orderService->lockForDeliveryman(id: (int) $id, deliverymanId: $deliverymanId, relations: self::LOCK_RELATIONS);

            if ($order === null) {
                return self::OUTCOME_NOT_FOUND;
            }

            if (! $this->orderService->hasCollectableCashOnDeliveryEditDue(order: $order)) {
                return self::OUTCOME_NOT_COLLECTABLE;
            }

            $this->orderService->settleEditDueAmount(order: $order);
            $this->orderEditHistoryService->markDuePaidByDeliveryman(
                id: $order->latestEditHistory->id,
                paymentMethod: $order->latestEditHistory->order_due_payment_method,
            );

            return self::OUTCOME_UPDATED;
        });

        if ($outcome === self::OUTCOME_NOT_FOUND) {
            return $this->orderNotFound();
        }

        if ($outcome === self::OUTCOME_NOT_COLLECTABLE) {
            return $this->responseFormatter(config: config('response.order_edit_due_not_collectable'));
        }

        return $this->responseFormatter(config: config('response.order_payment_status_updated'));
    }

    private function settlementBlocked(string $reason): JsonResponse
    {
        return $this->responseFormatter(config: config(match ($reason) {
            OrderService::REASON_OFFLINE_PAYMENT_UNCONFIRMED => 'response.order_status_offline_payment_unconfirmed',
            OrderService::REASON_EDIT_DUE_PAYMENT_UNCONFIRMED => 'response.order_status_edit_due_payment_unconfirmed',
            OrderService::REASON_EDIT_RETURN_PAYMENT_UNCONFIRMED => 'response.order_status_edit_return_payment_unconfirmed',
            default => 'response.order_status_edit_due_unpaid_before_delivery',
        }));
    }

    private function deliverymanId(Request $request): int
    {
        return (int) $request->attributes->get('delivery_man')->id;
    }

    private function orderNotFound(): JsonResponse
    {
        return $this->responseFormatter(config: config('response.order_not_found'));
    }

    private function orderAlreadyDelivered(): JsonResponse
    {
        return $this->responseFormatter(config: config('response.order_status_already_delivered'));
    }
}

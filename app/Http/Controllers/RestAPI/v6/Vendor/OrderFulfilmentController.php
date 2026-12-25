<?php

namespace App\Http\Controllers\RestAPI\v6\Vendor;

use App\Enums\OrderActor;
use App\Http\Controllers\RestAPI\v6\BaseApiController;
use App\Http\Requests\Shared\Order\AddressUpdateRequest;
use App\Http\Requests\Shared\Order\DigitalFileUploadAfterSellRequest;
use App\Http\Requests\Shared\Order\StatusUpdateRequest;
use App\Http\Requests\Vendor\Order\DetailsUpdateRequest;
use App\Http\Requests\Vendor\Order\ThirdPartyDeliveryRequest;
use App\Services\New\DeliveryManService;
use App\Services\New\OrderDetailService;
use App\Services\New\OrderExpectedDeliveryHistoryService;
use App\Services\New\OrderService;
use App\Services\New\OrderStatusService;
use App\Services\New\OrderTransactionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\ApiPlayground\app\Attributes\ApiDoc;

class OrderFulfilmentController extends BaseApiController
{
    private const STATUS_CHANGE_RELATIONS = ['customer', 'seller.shop', 'deliveryMan', 'latestEditHistory', 'details'];

    private const STATUS_WRITE_RELATIONS = ['customer', 'seller.shop', 'deliveryMan'];

    private const SELLER_USER_TYPE = 'seller';

    private const DELIVERY_TYPE_THIRD_PARTY = 'third_party_delivery';

    public function __construct(
        private readonly OrderService $orderService,
        private readonly OrderDetailService $orderDetailService,
        private readonly OrderExpectedDeliveryHistoryService $orderExpectedDeliveryHistoryService,
        private readonly OrderTransactionService $orderTransactionService,
        private readonly DeliveryManService $deliveryManService,
        private readonly OrderStatusService $orderStatusService,
    ) {}

    #[ApiDoc(
        summary: 'Change the status of a seller order',
        description: 'Delivering settles the seller wallet, the delivery man wallet, loyalty points and the referral bonus. Returning, failing or canceling restores stock.',
        tag: 'Orders (Seller)',
        status: [401, 403, 404, 422],
        guard: 'seller',
    )]
    public function updateStatus(StatusUpdateRequest $request, string $id): JsonResponse
    {
        $sellerId = $this->sellerId($request);
        $orderStatus = $request['order_status'];
        $order = $this->orderService->findForSeller(id: (int) $id, sellerId: $sellerId, relations: self::STATUS_CHANGE_RELATIONS);

        if ($order === null) {
            return $this->orderNotFound();
        }

        if ($this->orderService->isCustomerAccountDeleted(order: $order)) {
            return $this->responseFormatter(config: config('response.order_status_customer_deleted'));
        }

        $settlementBlocker = $this->orderService->getSettlementBlocker(order: $order, orderStatus: $orderStatus);

        if ($settlementBlocker !== null) {
            return $this->settlementBlocked(reason: $settlementBlocker);
        }

        $isDelivered = $orderStatus === OrderService::STATUS_DELIVERED;

        if ($this->orderService->isAlreadyDelivered(order: $order) || ($isDelivered && $this->orderTransactionService->isSettled(orderId: $order->id))) {
            return $this->responseFormatter(config: config('response.order_status_already_delivered'));
        }

        if ($isDelivered && $this->orderService->hasPendingDigitalFileUpload(order: $order)) {
            return $this->responseFormatter(config: config('response.order_status_digital_file_pending'));
        }

        $blocker = $this->orderStatusService->changeStatus(order: $order, orderStatus: $orderStatus, actorType: OrderActor::VENDOR, actorId: $sellerId);

        if ($blocker !== null) {
            return $this->statusChangeBlocked(blocker: $blocker);
        }

        return $this->responseFormatter(config: config('response.order_status_updated'));
    }

    #[ApiDoc(
        summary: 'Upload the file of a digital item sold as ready after sale',
        description: 'order_detail_id names the item of this order the file belongs to.',
        tag: 'Orders (Seller)',
        status: [401, 403, 404, 422],
        guard: 'seller',
    )]
    public function uploadDigitalFile(DigitalFileUploadAfterSellRequest $request, string $id): JsonResponse
    {
        $orderDetail = $this->orderDetailService->findForSeller(id: (int) $request['order_detail_id'], sellerId: $this->sellerId($request));

        if ($orderDetail === null || (int) $orderDetail->order_id !== (int) $id) {
            return $this->responseFormatter(config: config('response.order_item_not_found'));
        }

        if (! $this->orderDetailService->acceptsDigitalFileAfterSell(orderDetail: $orderDetail)) {
            return $this->responseFormatter(config: config('response.order_digital_file_not_applicable'));
        }

        $isUploaded = $this->orderDetailService->updateDigitalFileAfterSell(
            orderDetail: $orderDetail,
            file: $request->file('digital_file_after_sell'),
        );

        return $this->responseFormatter(config: config($isUploaded ? 'response.order_digital_file_uploaded' : 'response.order_digital_file_upload_failed'));
    }

    #[ApiDoc(
        summary: 'Manual third-party delivery assignment, no longer available',
        description: 'Always refused for an existing order: send the order to a delivery partner instead.',
        tag: 'Orders (Seller)',
        status: [401, 403, 404, 422],
        guard: 'seller',
    )]
    public function assignThirdPartyDelivery(ThirdPartyDeliveryRequest $request, string $id): JsonResponse
    {
        if ($this->orderService->findForSeller(id: (int) $id, sellerId: $this->sellerId($request)) === null) {
            return $this->orderNotFound();
        }

        return $this->responseFormatter(config: config('response.order_third_party_delivery_unavailable'));
    }

    #[ApiDoc(
        summary: 'Update the shipping or billing address of a seller order',
        description: 'Every address field is written; an omitted field is stored as null.',
        tag: 'Orders (Seller)',
        status: [401, 404, 422],
        guard: 'seller',
    )]
    public function updateAddress(AddressUpdateRequest $request, string $id): JsonResponse
    {
        $order = $this->orderService->findForSeller(id: (int) $id, sellerId: $this->sellerId($request));

        if ($order === null) {
            return $this->orderNotFound();
        }

        $this->orderService->updateAddressData(
            order: $order,
            addressType: $request['address_type'],
            address: $request->getAddressData(),
        );

        return $this->responseFormatter(config: config('response.order_address_updated'));
    }

    #[ApiDoc(
        summary: 'Update the delivery man, charge, expected date, status and payment status of a seller order',
        description: 'Each field is applied only when sent and different from the stored value.',
        tag: 'Orders (Seller)',
        status: [401, 403, 404, 422],
        guard: 'seller',
    )]
    public function updateItems(DetailsUpdateRequest $request, string $id): JsonResponse
    {
        $sellerId = $this->sellerId($request);
        $orderStatus = $request['order_status'];
        $order = $this->orderService->findForSeller(id: (int) $id, sellerId: $sellerId, relations: self::STATUS_CHANGE_RELATIONS);

        if ($order === null) {
            return $this->orderNotFound();
        }

        if ($order['payment_status'] == OrderService::PAYMENT_STATUS_PAID && $request['payment_status'] != OrderService::PAYMENT_STATUS_PAID) {
            return $this->responseFormatter(config: config('response.order_items_payment_status_cannot_revert'));
        }

        $settlementBlocker = $this->orderService->getSettlementBlocker(order: $order, orderStatus: $orderStatus);

        if ($settlementBlocker !== null) {
            return $this->settlementBlocked(reason: $settlementBlocker);
        }

        if ($orderStatus === OrderService::STATUS_DELIVERED && $this->orderService->hasPendingDigitalFileUpload(order: $order)) {
            return $this->responseFormatter(config: config('response.order_status_digital_file_pending'));
        }

        if ($request['delivery_type'] === self::DELIVERY_TYPE_THIRD_PARTY) {
            if (deliveryPartnerShipment($order->id) === null) {
                return $this->responseFormatter(config: config('response.order_third_party_delivery_unavailable'));
            }
        } elseif (! empty($request['delivery_man_id']) && $order['delivery_man_id'] != $request['delivery_man_id']) {
            if (! $this->deliveryManService->exists(params: ['id' => (int) $request['delivery_man_id'], 'seller_id' => $sellerId])) {
                return $this->responseFormatter(config: config('response.delivery_man_not_found'));
            }

            if ($this->orderService->isAlreadyDelivered(order: $order)) {
                return $this->responseFormatter(config: config('response.order_delivery_man_assign_not_allowed'));
            }

            $assignedOrder = $this->orderService->assignDeliveryMan(orderId: $order->id, sellerId: $sellerId, deliveryManId: (int) $request['delivery_man_id']);

            if ($assignedOrder !== null && $this->orderService->isDeliveryManChanged(order: $assignedOrder)) {
                $this->orderService->dispatchStatusNotification(
                    key: OrderService::NOTIFICATION_NEW_ORDER_ASSIGNED,
                    type: OrderService::NOTIFICATION_TYPE_DELIVERY_MAN,
                    order: $assignedOrder,
                );
            }
        }

        $deliverymanCharge = is_null($request['deliveryman_charge']) ? null : currencyConverter(amount: (float) $request['deliveryman_charge']);

        if (! is_null($deliverymanCharge) && (float) $order['deliveryman_charge'] != $deliverymanCharge) {
            $this->orderService->updateWhere(params: ['id' => $order->id], data: ['deliveryman_charge' => $deliverymanCharge]);
        }

        $this->updateExpectedDeliveryDate(order: $order, sellerId: $sellerId, expectedDeliveryDate: $request['expected_delivery_date']);

        if (! empty($orderStatus)) {
            $refusal = $this->changeStatusFromItemsUpdate(orderId: $order->id, sellerId: $sellerId, orderStatus: $orderStatus);

            if ($refusal !== null) {
                return $refusal;
            }
        }

        $order = $this->orderService->findForSeller(id: $order->id, sellerId: $sellerId, relations: self::STATUS_WRITE_RELATIONS);

        if ($order['payment_status'] != OrderService::PAYMENT_STATUS_PAID && $request['payment_status'] == OrderService::PAYMENT_STATUS_PAID) {
            if ($this->orderService->isCustomerAccountDeleted(order: $order)) {
                return $this->responseFormatter(config: config('response.order_status_customer_deleted'));
            }

            $this->orderService->update(id: $order->id, data: ['payment_status' => $request['payment_status']]);
        }

        return $this->responseFormatter(config: config('response.order_items_updated'));
    }

    private function changeStatusFromItemsUpdate(int $orderId, int $sellerId, string $orderStatus): ?JsonResponse
    {
        $order = $this->orderService->findForSeller(id: $orderId, sellerId: $sellerId, relations: self::STATUS_WRITE_RELATIONS);

        if ($this->orderService->isCustomerAccountDeleted(order: $order)) {
            return $this->responseFormatter(config: config('response.order_status_customer_deleted'));
        }

        $isDelivered = $orderStatus === OrderService::STATUS_DELIVERED;

        if ($this->orderService->isAlreadyDelivered(order: $order)
            || ($isDelivered && $this->orderTransactionService->isSettled(orderId: $order->id))) {
            return $this->responseFormatter(config: config('response.order_status_already_delivered'));
        }

        $blocker = $this->orderStatusService->changeStatus(order: $order, orderStatus: $orderStatus, actorType: OrderActor::VENDOR, actorId: $sellerId);

        return $blocker === null ? null : $this->statusChangeBlocked(blocker: $blocker);
    }

    private function updateExpectedDeliveryDate(Model $order, int $sellerId, ?string $expectedDeliveryDate): void
    {
        $orderInfo = $this->orderService->findForSeller(id: $order->id, sellerId: $sellerId, relations: ['deliveryMan']);

        if (! $this->orderService->hasExpectedDeliveryDateChanged(order: $orderInfo, expectedDeliveryDate: $expectedDeliveryDate)) {
            return;
        }

        DB::transaction(function () use ($order, $sellerId, $expectedDeliveryDate): void {
            $this->orderExpectedDeliveryHistoryService->create(data: [
                'order_id' => $order->id,
                'user_id' => $sellerId,
                'user_type' => self::SELLER_USER_TYPE,
                'expected_delivery_date' => $expectedDeliveryDate,
            ]);

            $this->orderService->updateWhere(params: ['id' => $order->id], data: ['expected_delivery_date' => $expectedDeliveryDate]);
        });

        $this->orderService->dispatchStatusNotification(
            key: OrderService::NOTIFICATION_EXPECTED_DELIVERY_DATE,
            type: OrderService::NOTIFICATION_TYPE_DELIVERY_MAN,
            order: $order,
        );
    }

    private function statusChangeBlocked(string $blocker): JsonResponse
    {
        return $this->responseFormatter(config: config(match ($blocker) {
            OrderStatusService::REASON_INSUFFICIENT_STOCK => 'response.order_status_insufficient_stock',
            OrderService::REASON_ALREADY_DELIVERED => 'response.order_status_already_delivered',
            OrderService::REASON_ORDER_CLOSED => 'response.order_status_order_closed',
            OrderService::REASON_SHIPPING_NOT_OWNED => 'response.order_status_shipping_not_owned',
            default => 'response.order_not_found',
        }));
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

    private function sellerId(Request $request): int
    {
        return (int) $request->attributes->get('seller')->id;
    }

    private function orderNotFound(): JsonResponse
    {
        return $this->responseFormatter(config: config('response.order_not_found'));
    }
}

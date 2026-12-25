<?php

namespace App\Builder;

use App\Events\RefundEvent;
use App\Events\RefundRequestPlacementRequestedEvent;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Services\New\CartService;
use App\Services\New\ColorService;
use App\Services\New\OrderDetailService;
use App\Services\New\OrderService;
use App\Services\New\OrderStatusHistoryService;
use App\Services\New\ProductRetailService;
use App\Services\New\RefundRequestService;
use App\Traits\PdfGenerator;
use App\Utils\DigitalFileStorage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Builder\app\Contracts\OrderActionsProvider as OrderActionsProviderContract;
use Modules\Builder\app\ValueObjects\StorefrontScope;
use RuntimeException;
use Throwable;

class OrderActionsProvider implements OrderActionsProviderContract
{
    use PdfGenerator;

    public function __construct(
        private readonly OrderDetailService $orderDetailService,
        private readonly ProductRetailService $productRetailService,
        private readonly OrderStatusHistoryService $orderStatusHistoryService,
        private readonly CartService $cartService,
        private readonly ColorService $colorService,
        private readonly OrderService $orderService,
        private readonly RefundRequestService $refundRequestService,
    ) {}

    public function cancellationReasons(): array
    {
        return [];
    }

    public function refundReasons(): array
    {
        return [];
    }

    public function cancel(?StorefrontScope $scope, int $orderId, ?int $customerId, ?string $guestPhone, ?string $reason = null, ?string $note = null): array
    {
        $order = $this->ownedOrder($orderId, $customerId, $guestPhone);
        if (! $order) {
            return ['success' => false, 'error' => translate('Not found') ?: 'Order not found.'];
        }

        if (! $this->isCancelableByCustomer(order: $order)) {
            return ['success' => false, 'error' => translate('Status not changable now') ?: 'This order can no longer be cancelled.'];
        }

        try {
            $isCanceled = DB::transaction(function () use ($orderId, $customerId, $reason, $note): bool {
                $lockedOrder = $this->orderService->lockForStatusChange(id: $orderId);

                if ($lockedOrder === null || ! $this->isCancelableByCustomer(order: $lockedOrder)) {
                    return false;
                }

                $this->restoreStockForCanceledOrder(orderId: $orderId);
                $this->orderStatusHistoryService->deleteOutdatedHistory(orderId: $orderId, orderStatus: OrderService::STATUS_CANCELED);
                $this->recordStatusHistory($orderId, $customerId, OrderService::STATUS_CANCELED);
                $this->orderService->update(id: $orderId, data: [
                    'cause' => $note ?: $reason,
                    'order_status' => OrderService::STATUS_CANCELED,
                ]);

                return true;
            });
        } catch (Throwable $exception) {
            Log::warning('Storefront order cancel failed', ['order_id' => $orderId, 'error' => $exception->getMessage()]);

            return ['success' => false, 'error' => translate('Could not cancel the order') ?: 'Could not cancel the order.'];
        }

        if (! $isCanceled) {
            return ['success' => false, 'error' => translate('Status not changable now') ?: 'This order can no longer be cancelled.'];
        }

        return ['success' => true, 'message' => translate('Canceled successfully') ?: 'Order cancelled.'];
    }

    public function requestRefund(?StorefrontScope $scope, int $orderId, int $customerId, string $customerReason, ?string $customerNote, array $imageFiles): array
    {
        $order = $this->orderService->findBy(params: ['id' => $orderId, 'customer_id' => $customerId, 'is_guest' => 0]);
        if (! $order) {
            return ['success' => false, 'error' => translate('Not found') ?: 'Order not found.'];
        }

        $details = $this->orderDetailService->getLinesWithoutRefundRequest(orderId: $orderId);

        if ($details->isEmpty()) {
            return ['success' => false, 'error' => translate('No refundable items in this order') ?: 'No refundable items in this order.'];
        }

        $refundDayLimit = getWebConfig(name: 'refund_day_limit');
        $refundableDetails = $details->filter(fn (OrderDetail $orderDetail): bool => $this->orderDetailService->getRefundRequestBlocker(orderDetail: $orderDetail, refundDayLimit: $refundDayLimit, orderStatus: $order['order_status']) === null);

        if ($refundableDetails->isEmpty()) {
            return ['success' => false, 'error' => translate('No refundable items in this order') ?: 'No refundable items in this order.'];
        }

        $images = $this->uploadRefundImages($imageFiles);
        $reason = $customerNote ? ($customerReason.' - '.$customerNote) : $customerReason;

        try {
            $placements = DB::transaction(function () use ($refundableDetails, $customerId, $reason, $images, $refundDayLimit): array {
                $placements = [];

                foreach ($refundableDetails as $orderDetail) {
                    $placement = new RefundRequestPlacementRequestedEvent(
                        orderDetailId: $orderDetail->id,
                        customerId: $customerId,
                        refundReason: $reason,
                        images: $images,
                        refundDayLimit: $refundDayLimit,
                    );
                    event($placement);

                    if ($placement->failureReason !== null) {
                        throw new RuntimeException('Refund request refused for order detail '.$orderDetail->id.': '.$placement->failureReason);
                    }

                    $placements[] = $placement;
                }

                return $placements;
            });
        } catch (Throwable $exception) {
            Log::warning('Storefront refund request failed', ['order_id' => $orderId, 'error' => $exception->getMessage()]);

            return ['success' => false, 'error' => translate('Could not submit the refund request') ?: 'Could not submit the refund request.'];
        }

        foreach ($placements as $placement) {
            event(new RefundEvent(status: 'refund_request', order: $order, refund: $placement->refundRequest, orderDetails: $placement->orderDetail));
        }

        return ['success' => true, 'message' => translate('Refund requested successfully') ?: 'Refund requested.'];
    }

    public function switchToCod(?StorefrontScope $scope, int $orderId, ?int $customerId, ?string $guestPhone): array
    {
        $order = $this->ownedOrder($orderId, $customerId, $guestPhone);
        if (! $order) {
            return ['success' => false, 'error' => translate('Not found') ?: 'Order not found.'];
        }

        $isSwitched = $this->isSwitchableToCod(order: $order) && DB::transaction(function () use ($orderId): bool {
            $lockedOrder = $this->orderService->lockForStatusChange(id: $orderId);

            if ($lockedOrder === null || ! $this->isSwitchableToCod(order: $lockedOrder)) {
                return false;
            }

            $this->orderService->update(id: $orderId, data: [
                'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
                'order_status' => OrderService::STATUS_PENDING,
            ]);

            return true;
        });

        if (! $isSwitched) {
            return ['success' => false, 'error' => translate('Payment method cannot be changed for this order') ?: 'Payment method cannot be changed for this order.'];
        }

        return ['success' => true, 'message' => translate('Payment method updated') ?: 'Switched to cash on delivery.'];
    }

    private function isSwitchableToCod(Order $order): bool
    {
        return $order->payment_status !== OrderService::PAYMENT_STATUS_PAID
            && $order->payment_method !== OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY
            && in_array($order->order_status, [OrderService::STATUS_PENDING, OrderService::STATUS_FAILED], true);
    }

    public function repay(?StorefrontScope $scope, int $orderId, int $customerId, string $paymentMethod): array
    {
        return ['success' => false, 'error' => translate('Online repayment is currently unavailable') ?: 'Online repayment is currently unavailable.'];
    }

    public function reorder(?StorefrontScope $scope, int $orderId, int $customerId): array
    {
        $order = $this->orderService->findBy(params: ['id' => $orderId, 'customer_id' => $customerId, 'is_guest' => 0]);
        if (! $order) {
            return ['success' => false, 'error' => translate('Not found') ?: 'Order not found.'];
        }

        try {
            $orderDetails = $this->orderDetailService->getList(dataLimit: 'all', filters: ['order_id' => $orderId]);
            $data = $this->cartService->addOrderItemsAgain(
                orderDetails: $orderDetails,
                products: $this->productRetailService->getActiveCartProducts(ids: $orderDetails->pluck('product_id')->all()),
                colorCodesByName: $this->colorService->getCodeMapByName(),
                customerId: $customerId,
            );
        } catch (Throwable $exception) {
            Log::warning('Storefront reorder failed', ['order_id' => $orderId, 'error' => $exception->getMessage()]);

            return ['success' => false, 'error' => translate('Could not reorder') ?: 'Could not reorder.'];
        }

        $added = (int) ($data['add_to_cart_count'] ?? 0);
        $errors = $this->getReorderErrorMessages(errorReasons: $data['errorReasons'] ?? []);

        return [
            'success' => $added > 0,
            'message' => $added > 0 ? (translate('Added to cart successfully') ?: 'Added to cart.') : (translate('Some items could not be added') ?: 'Some items could not be added.'),
            'count' => $added,
            'errors' => array_values((array) $errors),
        ];
    }

    public function downloadInvoice(?StorefrontScope $scope, int $orderId, ?int $customerId, ?string $guestPhone = null): array
    {
        $order = $this->ownedOrder($orderId, $customerId, $guestPhone);
        if (! $order) {
            return ['success' => false, 'error' => translate('Not found') ?: 'Order not found.'];
        }

        $order->load(['seller', 'shipping', 'latestEditHistory']);

        try {
            loadCurrency();
            $invoiceSettings = getWebConfig(name: 'invoice_settings');
            $view = \View::make(VIEW_FILE_NAMES['order_invoice'], compact('order', 'invoiceSettings'));
            $this->generatePdf(view: $view, filePrefix: 'order_invoice_', filePostfix: $order->id, pdfType: 'invoice', requestFrom: 'web');
        } catch (Throwable $exception) {
            Log::warning('Storefront invoice generation failed', ['order_id' => $orderId, 'error' => $exception->getMessage()]);

            return ['success' => false, 'error' => translate('Could not generate the invoice') ?: 'Could not generate the invoice.'];
        }

        return ['success' => true];
    }

    public function downloadDigitalProduct(?StorefrontScope $scope, int $orderDetailId, ?int $customerId, ?string $guestPhone): array
    {
        $detail = $this->orderDetailService->find(id: $orderDetailId, relations: ['order']);
        if (! $detail || ! $detail->order) {
            return ['success' => false, 'error' => translate('Not found') ?: 'Order not found.'];
        }

        if (! $this->ownedOrder((int) $detail->order_id, $customerId, $guestPhone)) {
            return ['success' => false, 'error' => translate('Not found') ?: 'Order not found.'];
        }

        if ($detail->order->payment_status !== 'paid') {
            return ['success' => false, 'error' => translate('Payment must be confirmed first') ?: 'Payment must be confirmed first.'];
        }

        $digitalFile = DigitalFileStorage::orderDetailFile(orderDetail: $detail);

        if ($digitalFile === null) {
            return ['success' => false, 'error' => translate('Not found') ?: 'File not found.'];
        }

        return [
            'success' => true,
            'file_path' => DigitalFileStorage::orderFileLink(orderDetailId: $detail->id),
            'file_name' => $digitalFile['name'],
        ];
    }

    private function ownedOrder(int $orderId, ?int $customerId, ?string $guestPhone): ?Order
    {
        if (! $customerId && ! $guestPhone) {
            return null;
        }

        return $this->orderService->findForStorefrontOwner(
            id: $orderId,
            customerId: $customerId ?: null,
            guestPhone: $customerId ? null : trim($guestPhone),
        );
    }

    private function isCancelableByCustomer(Order $order): bool
    {
        return $order->payment_method === OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY && $order->order_status === OrderService::STATUS_PENDING;
    }

    private function restoreStockForCanceledOrder(int $orderId): void
    {
        $orderDetails = $this->orderDetailService->getList(dataLimit: 'all', filters: ['order_id' => $orderId]);

        foreach ($orderDetails as $orderDetail) {
            $stockColumns = $this->productRetailService->updateStockForOrderDetail(orderDetail: $orderDetail, status: OrderService::STATUS_CANCELED);

            if ($stockColumns !== null) {
                $this->orderDetailService->updateWhere(params: ['id' => $orderDetail['id']], data: $stockColumns);
            }
        }
    }

    private function getReorderErrorMessages(array $errorReasons): array
    {
        return array_map(static fn (array $error): string => match ($error['reason'] ?? null) {
            CartService::REASON_PRODUCT_NOT_AVAILABLE => $error['name'].translate('Currently not available'),
            CartService::REASON_NOT_ENOUGH_STOCK => $error['name'].translate('Not enough stock, or below the minimum order quantity.'),
            CartService::REASON_VARIATION_NOT_ENOUGH_STOCK => $error['name'].translate('Variation does not have enough stock to fulfill the requested quantity.'),
            CartService::REASON_DIGITAL_FILE_MISSING => translate('This ready product is missing its file. Upload it before proceeding.'),
            default => translate('Some items could not be added'),
        }, $errorReasons);
    }

    private function recordStatusHistory(int $orderId, ?int $customerId, string $status): void
    {
        $this->orderStatusHistoryService->create(data: [
            'order_id' => $orderId,
            'user_id' => $customerId,
            'user_type' => OrderStatusHistoryService::USER_TYPE_CUSTOMER,
            'status' => $status,
        ]);
    }

    private function uploadRefundImages(array $imageFiles): array
    {
        $images = [];
        foreach ($imageFiles as $file) {
            if (! $file) {
                continue;
            }
            try {
                $images = [...$images, ...$this->refundRequestService->uploadImages(images: [$file])];
            } catch (Throwable $exception) {
                Log::warning('Refund image upload failed', ['error' => $exception->getMessage()]);
            }
        }

        return $images;
    }
}

<?php

namespace App\Http\Controllers\Web\v6;

use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\Review\AddRequest;
use App\Http\Requests\Customer\Review\DeleteImageRequest;
use App\Http\Requests\Customer\Review\DeliverymanAddRequest;
use App\Services\New\OrderDetailService;
use App\Services\New\OrderService;
use App\Services\New\ReviewService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Arr;

class ReviewController extends Controller
{
    public function __construct(
        private readonly ReviewService $reviewService,
        private readonly OrderService $orderService,
        private readonly OrderDetailService $orderDetailService,
    ) {}

    public function store(AddRequest $request): RedirectResponse
    {
        $customerId = (int) auth('customer')->id();
        $blockingReason = $this->orderDetailService->getProductReviewBlockingReason(
            orderId: $request['order_id'],
            productId: $request['product_id'],
            customerId: $customerId,
        );

        if ($blockingReason !== null) {
            ToastMagic::error($this->reviewRefusalMessage(reason: $blockingReason));

            return redirect()->back();
        }

        $images = Arr::wrap($request->file('fileUpload') ?? []);
        $disallowedExtension = $this->reviewService->hasDisallowedExtension(files: $images);

        if ($disallowedExtension !== null) {
            ToastMagic::error(translate('Invalid file format given').$disallowedExtension);

            return redirect()->back();
        }

        $review = $this->reviewService->createOrUpdateForProduct(
            customerId: $customerId,
            productId: $request['product_id'],
            orderId: $request['order_id'],
            comment: $request['comment'],
            rating: (int) $request['rating'],
            reviewId: $request['review_id'],
            images: $images,
        );

        if ($review === null) {
            ToastMagic::error(translate('This review was not found'));

            return redirect()->back();
        }

        ToastMagic::success(translate('Review added successfully'));

        return redirect()->back();
    }

    public function storeDeliverymanReview(DeliverymanAddRequest $request): RedirectResponse
    {
        $customerId = (int) auth('customer')->id();

        $order = $this->orderService->findBy(params: [
            'id' => $request['order_id'],
            'customer_id' => $customerId,
            'is_guest' => 0,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
        ], relations: []);

        if ($order?->delivery_man_id === null) {
            ToastMagic::error(translate('Invalid review'));

            return redirect('/');
        }

        $this->reviewService->upsertDeliverymanReview(
            customerId: $customerId,
            deliveryManId: (int) $order->delivery_man_id,
            orderId: $request['order_id'],
            comment: $request['comment'],
            rating: (int) $request['rating'],
        );

        ToastMagic::success(translate('Review added successfully'));

        return back();
    }

    public function deleteImage(DeleteImageRequest $request): JsonResponse
    {
        $review = $this->reviewService->findBy(params: ['id' => $request['id'], 'customer_id' => (int) auth('customer')->id()], relations: []);

        if ($review === null || ! $this->reviewService->removeAttachment(reviewId: $review['id'], fileName: $request['name'])) {
            return response()->json(['message' => translate('Invalid review')], 404);
        }

        return response()->json(['message' => translate('Review image removed successfully')], 200);
    }

    private function reviewRefusalMessage(string $reason): string
    {
        return match ($reason) {
            OrderDetailService::REASON_REVIEW_ORDER_NOT_FOUND => translate('Order not found'),
            OrderDetailService::REASON_REVIEW_PRODUCT_NOT_IN_ORDER => translate('Product not found'),
            default => translate('You can review a product after the order has been delivered'),
        };
    }
}

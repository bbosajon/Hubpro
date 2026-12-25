<?php

namespace App\Http\Controllers\Web\v6;

use App\Events\RefundEvent;
use App\Events\RefundRequestPlacementRequestedEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\Order\RefundAddRequest;
use App\Services\New\CustomerService;
use App\Services\New\OrderDetailService;
use App\Services\New\OrderDetailsRewardsService;
use App\Services\New\OrderService;
use App\Services\New\ProductRetailService;
use App\Services\New\RefundRequestService;
use App\Services\New\ReviewService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class RefundController extends Controller
{
    private const REFUND_REQUEST_VIEW_KEY = 'refund_request';

    private const REFUND_EVENT_STATUS = 'refund_request';

    private const REGISTERED_CUSTOMER_ORDER = '0';

    public function __construct(
        private readonly OrderDetailService $orderDetailService,
        private readonly OrderService $orderService,
        private readonly OrderDetailsRewardsService $orderDetailsRewardsService,
        private readonly CustomerService $customerService,
        private readonly RefundRequestService $refundRequestService,
        private readonly ProductRetailService $productRetailService,
        private readonly ReviewService $reviewService,
    ) {}

    public function create(int|string $id): View|RedirectResponse
    {
        $orderLine = $this->findCustomerOrderLine(orderDetailId: $id);
        $product = $orderLine === null ? null : $this->productRetailService->find(id: $orderLine['orderDetail']->product_id);

        if ($product === null) {
            ToastMagic::error(translate('Not found'));

            return back();
        }

        if ($this->hasInsufficientLoyaltyPoints(requiredPoints: $this->orderDetailsRewardsService->getLoyaltyPointForOrderDetail(orderDetailId: $id))) {
            ToastMagic::warning(translate('You do not have sufficient loyalty points to refund this order').'!!');

            return back();
        }

        $refundBlocker = $this->orderDetailService->getRefundRequestBlocker(orderDetail: $orderLine['orderDetail'], refundDayLimit: getWebConfig(name: 'refund_day_limit'), orderStatus: $orderLine['order']['order_status']);

        if ($refundBlocker !== null) {
            ToastMagic::error($this->refundBlockerMessage(reason: $refundBlocker));

            return back();
        }

        if (! hasThemeView(key: self::REFUND_REQUEST_VIEW_KEY)) {
            ToastMagic::info(translate('You can request a refund from the order details page'));

            return redirect()->route('account-order-details', ['id' => $orderLine['orderDetail']->order_id]);
        }

        return view(themeViewName(key: self::REFUND_REQUEST_VIEW_KEY), [
            'order_details' => $orderLine['orderDetail'],
            'product' => $product,
            'refundDetailsSummery' => $this->orderDetailService->getRefundDetails(orderDetail: $orderLine['orderDetail'], order: $orderLine['order']),
        ]);
    }

    public function details(Request $request, int|string $id): View|JsonResponse|RedirectResponse
    {
        $orderLine = $this->findCustomerOrderLine(orderDetailId: $id);
        $product = $orderLine === null ? null : $this->productRetailService->find(id: $orderLine['orderDetail']->product_id);

        if ($product === null) {
            if ($request->ajax()) {
                return response()->json(['status' => 0, 'message' => translate('Not found')]);
            }

            ToastMagic::error(translate('Not found'));

            return redirect()->back();
        }

        $viewData = [
            'order_details' => $orderLine['orderDetail'],
            'refund' => $this->refundRequestService->findBy(
                params: ['customer_id' => auth('customer')->id(), 'order_details_id' => $orderLine['orderDetail']->id],
                relations: ['product', 'order'],
            ),
            'product' => $product,
            'order' => $orderLine['order'],
            'refundDetailsSummery' => $this->orderDetailService->getRefundDetails(orderDetail: $orderLine['orderDetail'], order: $orderLine['order']),
        ];

        if ($request->ajax()) {
            return response()->json([
                'status' => 1,
                'view' => view(themeViewName(key: 'refund_details'), $viewData)->render(),
            ]);
        }

        return view(themeViewName(key: 'refund_details'), $viewData);
    }

    public function store(RefundAddRequest $request): RedirectResponse
    {
        $images = $request->file('images') ?? [];
        $disallowedExtension = $this->reviewService->hasDisallowedExtension(files: $images);

        if ($disallowedExtension !== null) {
            ToastMagic::error(translate('Invalid file format given').$disallowedExtension);

            return redirect()->back();
        }

        $orderLine = $this->findCustomerOrderLine(orderDetailId: $request['order_details_id']);

        if ($orderLine === null) {
            ToastMagic::error(translate('Not found'));

            return back();
        }

        $orderDetail = $orderLine['orderDetail'];
        $order = $orderLine['order'];

        $loyaltyReward = $this->orderDetailsRewardsService->findBy(params: [
            'order_details_id' => $orderDetail->id,
            'reward_type' => OrderDetailsRewardsService::REWARD_TYPE_LOYALTY_POINT,
        ]);

        if ($loyaltyReward && $this->hasInsufficientLoyaltyPoints(requiredPoints: $loyaltyReward['reward_amount'])) {
            ToastMagic::warning(translate('You do not have sufficient loyalty points to refund this order').'!!');

            return back();
        }

        $refundBlocker = $this->orderDetailService->getRefundRequestBlocker(orderDetail: $orderDetail, refundDayLimit: getWebConfig(name: 'refund_day_limit'), orderStatus: $order['order_status']);

        if ($refundBlocker !== null) {
            ToastMagic::error($this->refundBlockerMessage(reason: $refundBlocker));

            return back();
        }

        $placement = new RefundRequestPlacementRequestedEvent(
            orderDetailId: $orderDetail->id,
            customerId: auth('customer')->id(),
            refundReason: $request['refund_reason'],
            images: $this->refundRequestService->uploadImages(images: $images),
            refundDayLimit: getWebConfig(name: 'refund_day_limit'),
        );
        event($placement);

        if ($placement->failureReason !== null) {
            ToastMagic::error($this->refundBlockerMessage(reason: $placement->failureReason));

            return back();
        }

        event(new RefundEvent(status: self::REFUND_EVENT_STATUS, order: $order, refund: $placement->refundRequest, orderDetails: $placement->orderDetail));

        ToastMagic::success(translate('Refund requested successfully'));

        return redirect()->route('account-order-details', ['id' => $orderDetail->order_id]);
    }

    private function refundBlockerMessage(string $reason): string
    {
        return match ($reason) {
            OrderDetailService::REASON_REFUND_ALREADY_REQUESTED => translate('A refund has already been requested for this item.'),
            OrderDetailService::REASON_REFUND_NOT_DELIVERED => translate('A refund can be requested only after the item is delivered.'),
            OrderDetailService::REASON_REFUND_WINDOW_EXPIRED => translate('The refund period for this item has ended.'),
            default => translate('Not found'),
        };
    }

    /** @return array{orderDetail: Model, order: Model}|null */
    private function findCustomerOrderLine(mixed $orderDetailId): ?array
    {
        if (! auth('customer')->check()) {
            return null;
        }

        $orderDetail = $this->orderDetailService->find(id: $orderDetailId);

        if ($orderDetail === null) {
            return null;
        }

        $order = $this->orderService->findBy(params: [
            'id' => $orderDetail->order_id,
            'customer_id' => auth('customer')->id(),
            'is_guest' => self::REGISTERED_CUSTOMER_ORDER,
        ]);

        return $order === null ? null : ['orderDetail' => $orderDetail, 'order' => $order];
    }

    private function hasInsufficientLoyaltyPoints(int|float|string $requiredPoints): bool
    {
        return $this->customerService->find(id: auth('customer')->id())['loyalty_point'] < $requiredPoints;
    }
}

<?php

namespace App\Http\Controllers\Web\v6;

use App\Enums\BusinessModule;
use App\Enums\GlobalConstant;
use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\Order\TrackOrderIndexRequest;
use App\Services\New\CustomerService;
use App\Services\New\OfflinePaymentMethodService;
use App\Services\New\OrderDetailService;
use App\Services\New\OrderEditHistoryService;
use App\Services\New\OrderService;
use App\Services\New\OrderStatusHistoryService;
use App\Services\New\RobotsMetaContentService;
use App\Services\New\SettingService;
use App\Utils\OrderManager;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection as SupportCollection;

class TrackOrderController extends Controller
{
    private const FROM_ORDER_DETAILS = 1;

    private const POS_ORDER_TYPE = 'POS';

    private const TERMINAL_STATUSES = ['order_canceled', 'order_returned', 'order_failed'];

    private const PHYSICAL_STATUSES = ['order_placed', 'order_confirmed', 'preparing_for_shipment', 'order_is_on_the_way', 'order_delivered'];

    private const DIGITAL_STATUSES = ['order_placed', 'order_confirmed', 'order_delivered'];

    private const PAYMENT_METHOD_OFFLINE = 'offline_payment';

    private const PAYMENT_METHOD_CASH_ON_DELIVERY = 'cash_on_delivery';

    private const PAYMENT_PAID = 'paid';

    private const PAYMENT_UNPAID = 'unpaid';

    private const RETURN_PAYMENT_PENDING = 'pending';

    private const RETURN_PAYMENT_RETURNED = 'returned';

    public function __construct(
        private readonly OrderService $orderService,
        private readonly OrderDetailService $orderDetailService,
        private readonly OrderEditHistoryService $orderEditHistoryService,
        private readonly OrderStatusHistoryService $orderStatusHistoryService,
        private readonly CustomerService $customerService,
        private readonly OfflinePaymentMethodService $offlinePaymentMethodService,
        private readonly RobotsMetaContentService $robotsMetaContentService,
        private readonly SettingService $settingService,
    ) {}

    public function index(TrackOrderIndexRequest $request): View
    {
        return view(themeViewName(key: 'tracking-page'), [
            'robotsMetaContentData' => $this->robotsMetaContentService->findByPageNameOrDefault(
                pageName: RobotsMetaContentService::PAGE_NAME_TRACK_ORDER,
            ),
            'trackResultUrl' => route('track-order.result'),
            'trackClearUrl' => route('track-order.index'),
            'typedOrderId' => (string) $request->validated('order_id', ''),
            'typedPhoneNumber' => (string) $request->validated('phone_number', ''),
            'moduleTabs' => customerProfileModuleTabs(menuKey: 'track-order', activeModule: BusinessModule::RETAIL),
        ]);
    }

    public function result(Request $request): View|RedirectResponse
    {
        $customer = auth('customer')->user();

        $order = $customer === null
            ? $this->findOrderForVisitor(orderId: $request['order_id'], phoneNumber: $request['phone_number'])
            : $this->findOrderForCustomer(
                orderId: $request['order_id'],
                phoneNumber: $request['phone_number'],
                customer: $customer,
                isFromOrderDetails: $request['from_order_details'] == self::FROM_ORDER_DETAILS,
            );

        if ($order === null) {
            ToastMagic::error(translate('Invalid Order Id or Phone Number'));

            return redirect()->route('track-order.index', ['order_id' => $request['order_id'], 'phone_number' => $request['phone_number']]);
        }

        if ($order['order_type'] == OrderService::SOURCE_POS) {
            ToastMagic::error($order['seller_is'] == OrderService::SELLER_IS_SELLER
                ? translate('This order was created by the vendor from POS. Please contact the vendor to know more details.')
                : translate('This order was created by the admin from POS. Please contact the admin to know more details.'));

            return redirect()->back();
        }

        return view(themeViewName(key: 'track_order'), $this->getTrackResultViewData(order: $order, phoneNumber: $request['phone_number']));
    }

    public function last(): View|RedirectResponse
    {
        $order = auth('customer')->check()
            ? $this->orderService->findLatestForCustomer(customerId: (int) auth('customer')->id())
            : null;

        if ($order === null) {
            return redirect()->route('track-order.index')->with('Error', translate('Invalid Order Id or Phone Number'));
        }

        return view(themeViewName(key: 'track_order'), $this->getTrackResultViewData(order: $order, phoneNumber: null));
    }

    public function orderWiseResult(Request $request): View|RedirectResponse
    {
        if (! auth('customer')->check()) {
            return back();
        }

        $order = blank($request['order_id'])
            ? null
            : $this->orderService->findByDetailCustomer(
                id: $request['order_id'],
                customerId: (int) auth('customer')->id(),
                relations: ['orderDetails', 'seller.shop'],
            );

        if ($order === null) {
            ToastMagic::warning(translate('Invalid order'));

            return redirect()->route('account-oder');
        }

        $isOrderOnlyDigital = $this->orderService->isOnlyDigital($order);

        return view(themeViewName(key: 'track_order_wise_result'), [
            'refundSummaries' => $this->getRefundSummaries(order: $order),
            'orderDetails' => $order,
            'isOrderOnlyDigital' => $isOrderOnlyDigital,
            ...$this->getTrackTimeline(order: $order, isOrderOnlyDigital: $isOrderOnlyDigital),
            'paymentGatewayList' => $this->getPaymentGatewayList(),
            'cashOnDeliveryStatus' => getWebConfig(name: 'cash_on_delivery'),
            'offlinePaymentMethods' => $this->getActiveOfflinePaymentMethods(),
            'offlinePaymentStatus' => getWebConfig(name: 'offline_payment'),
        ]);
    }

    private function getRefundSummaries(Model $order): array
    {
        return $this->orderDetailService->getRefundDetailsForOrder(order: $order);
    }

    private function getTrackResultViewData(Model $order, mixed $phoneNumber): array
    {
        $isOrderOnlyDigital = $this->orderService->isOnlyDigital($order);
        $orderEditPaymentHistory = $this->orderEditHistoryService->getList(dataLimit: 'all', filters: ['order_id' => $order->id]);

        return [
            'orderDetails' => $order,
            'deliveryPartnerTracking' => deliveryPartnerTrackingInfo($order),
            'user_phone' => $phoneNumber ?? '',
            'order_verification_status' => getWebConfig(name: 'order_verification'),
            'orderEditPaymentHistory' => $orderEditPaymentHistory,
            'isOrderOnlyDigital' => $isOrderOnlyDigital,
            'paymentGatewayList' => $this->getPaymentGatewayList(),
            'cashOnDeliveryStatus' => getWebConfig(name: 'cash_on_delivery'),
            'isPhysicalProduct' => $this->orderDetailService->hasPhysicalProduct(orderId: $order->id),
            'offlinePaymentStatus' => getWebConfig(name: 'offline_payment'),
            'digitalPayment' => getWebConfig(name: 'digital_payment')['status'],
            'walletStatus' => getWebConfig(name: 'wallet_status'),
            'offlinePaymentMethods' => $this->getActiveOfflinePaymentMethods(),
            'availablePaymentMethod' => [],
            'showOnlyPaymentInfo' => $this->showsOnlyPaymentInfo(order: $order),
            'orderItemRows' => $this->getOrderItemRows(order: $order),
            'orderTotals' => $this->getOrderTotals(order: $order),
            ...$this->getTrackTimeline(order: $order, isOrderOnlyDigital: $isOrderOnlyDigital),
        ];
    }

    private function getTrackTimeline(Model $order, bool $isOrderOnlyDigital): array
    {
        $timeline = $this->orderStatusHistoryService->getTrackingTimeline(
            orderId: $order['id'],
            orderPlacedAt: $order['created_at'],
            isOrderOnlyDigital: $isOrderOnlyDigital,
        );
        $trackOrderArray = [
            'history' => $this->addTrackingStepLabels(history: $timeline['history']),
            'is_digital_order' => $timeline['is_digital_order'],
        ];
        $history = collect($trackOrderArray['history']);

        $activeTerminalStatus = collect(self::TERMINAL_STATUSES)->first(
            fn (string $terminalStatus) => ($history->get($terminalStatus)['status'] ?? false) == true,
        );

        $statusesToShow = $trackOrderArray['is_digital_order'] ? self::DIGITAL_STATUSES : self::PHYSICAL_STATUSES;

        if ($activeTerminalStatus !== null) {
            $statusesToShow[] = $activeTerminalStatus;
        }

        $visibleStatuses = $history
            ->filter(fn (array $statusData, string $statusKey) => in_array($statusKey, $statusesToShow))
            ->map(fn (array $statusData, string $statusKey) => [...$statusData, 'is_terminal' => in_array($statusKey, self::TERMINAL_STATUSES)]);

        $splitAt = (int) ceil($visibleStatuses->count() / 2);

        return [
            'trackOrderArray' => $trackOrderArray,
            'visibleStatuses' => $visibleStatuses,
            'firstColumn' => $visibleStatuses->take($splitAt),
            'secondColumn' => $visibleStatuses->slice($splitAt),
        ];
    }

    private function addTrackingStepLabels(array $history): array
    {
        $labels = [
            'order_placed' => translate('Order Placed'),
            'order_confirmed' => translate('Order confirmed'),
            'preparing_for_shipment' => translate('Preparing for shipment'),
            'order_is_on_the_way' => translate('Order is on the way'),
            'order_delivered' => translate('Order Delivered'),
            'order_returned' => translate('Order returned'),
            'order_failed' => translate('Order failed'),
            'order_canceled' => translate('Order canceled'),
        ];

        return array_map(static fn (array $step): array => [...$step, 'label' => $labels[$step['key']] ?? $step['key']], $history);
    }

    private function getOrderItemRows(Model $order): SupportCollection
    {
        return $order->orderDetails->values()->map(function (Model $item, int $index): array {
            $productDetails = $item->product ?? json_decode($item->product_details);

            return [
                'number' => $index + 1,
                'item' => $item,
                'product_name' => $productDetails?->name,
                'line_price' => $item['price'] * $item['qty'],
                'line_total' => ($item['price'] * $item['qty']) - $item['discount'],
            ];
        });
    }

    private function getOrderTotals(Model $order): array
    {
        $summary = OrderManager::getOrderTotalPriceSummary(order: (clone $order)->setRelation('details', $order->orderDetails));

        return [
            'sub_total' => $summary['itemPrice'],
            'discount_on_product' => $summary['itemDiscount'],
            'shipping_cost' => $summary['shippingTotal'],
            'extra_discount' => $summary['extraDiscount'],
            'coupon_discount' => $summary['couponDiscount'],
            'refer_and_earn_discount' => $summary['referAndEarnDiscount'],
            'total_amount' => $summary['totalAmount'],
            'shows_extra_discount' => $order['order_type'] == self::POS_ORDER_TYPE || ($order['is_shipping_free'] != 1 && $summary['extraDiscount'] > 0),
            'shows_referral_discount' => $summary['referAndEarnDiscount'] > 0,
        ];
    }

    private function showsOnlyPaymentInfo(Model $order): bool
    {
        if ($order->edited_status != 1) {
            return false;
        }

        $editHistory = $order->latestEditHistory;
        $dueMethod = $editHistory?->order_due_payment_method;
        $dueStatus = $editHistory?->order_due_payment_status;
        $returnStatus = $editHistory?->order_return_payment_status;
        $isDueMethodSettledOffline = $dueMethod == self::PAYMENT_METHOD_OFFLINE || $dueMethod == self::PAYMENT_METHOD_CASH_ON_DELIVERY;

        return $isDueMethodSettledOffline
            || $dueStatus == self::PAYMENT_PAID
            || ($dueStatus == self::PAYMENT_UNPAID && $editHistory?->order_due_amount > 0)
            || $returnStatus === self::RETURN_PAYMENT_PENDING
            || $returnStatus == self::RETURN_PAYMENT_RETURNED;
    }

    private function findOrderForVisitor(mixed $orderId, mixed $phoneNumber): ?Model
    {
        $order = $this->orderService->findBy(
            params: ['id' => $orderId, 'order_type' => OrderService::ORDER_TYPE_DEFAULT],
            relations: ['shippingAddress', 'billingAddress', 'details', 'latestEditHistory', 'orderDetails.product'],
        );

        if ($order !== null && $order->is_guest) {
            return $this->orderService->matchesGuestPhone(order: $order, phoneNumber: $phoneNumber) ? $order : null;
        }

        $registeredCustomer = filled($phoneNumber) ? $this->customerService->findBy(params: ['phone' => $phoneNumber]) : null;

        if ($registeredCustomer === null || blank($orderId)) {
            return null;
        }

        return $this->orderService->findByDetailCustomer(
            id: $orderId,
            customerId: (int) $registeredCustomer->id,
            relations: ['latestEditHistory', 'orderDetails.product'],
        );
    }

    private function findOrderForCustomer(mixed $orderId, mixed $phoneNumber, Authenticatable $customer, bool $isFromOrderDetails): ?Model
    {
        if (blank($orderId)) {
            return null;
        }

        $relations = ['details', 'latestEditHistory', 'orderDetails.product'];

        if ($isFromOrderDetails) {
            return $this->orderService->findByDetailCustomer(id: $orderId, customerId: (int) $customer->id, relations: $relations);
        }

        $order = $this->orderService->findBy(
            params: ['id' => $orderId],
            relations: ['shippingAddress', 'billingAddress', ...$relations],
        );

        if ($order !== null && $order->is_guest) {
            return $this->orderService->matchesGuestPhone(order: $order, phoneNumber: $phoneNumber) ? $order : null;
        }

        if ($customer->phone == $phoneNumber) {
            return $this->orderService->findByDetailCustomer(id: $orderId, customerId: (int) $customer->id, relations: $relations);
        }

        return null;
    }

    private function getActiveOfflinePaymentMethods(): Collection
    {
        return $this->offlinePaymentMethodService->getList(
            dataLimit: 'all',
            filters: ['status' => OfflinePaymentMethodService::STATUS_ACTIVE],
        );
    }

    private function getPaymentGatewayList(): Collection
    {
        return $this->settingService->getList(dataLimit: 'all', filters: array_filter([
            'settings_type' => SettingService::PAYMENT_CONFIG_TYPE,
            'is_active' => 1,
            'key_name' => config('get_payment_publish_status') == 1 ? null : GlobalConstant::DEFAULT_PAYMENT_GATEWAYS,
        ], static fn ($value) => $value !== null));
    }
}

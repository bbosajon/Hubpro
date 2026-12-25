<?php

namespace App\Http\Controllers\Admin;

use App\Enums\LedgerAccount;
use App\Http\Controllers\BaseController;
use App\Http\Requests\Shared\Dashboard\OrderStatusRequest;
use App\Http\Requests\Shared\Dashboard\StatisticsRequest;
use App\Services\DashboardChartService;
use App\Services\DashboardService;
use App\Services\New\Analytics\AdminDashboardBuilder;
use App\Services\New\BrandService;
use App\Services\New\ChattingService;
use App\Services\New\CustomerService;
use App\Services\New\DeliveryManService;
use App\Services\New\Ledger\LedgerReportService;
use App\Services\New\OrderService;
use App\Services\New\OrderTransactionService;
use App\Services\New\RestockProductService;
use App\Services\New\VendorService;
use App\Utils\Helpers;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends BaseController
{
    private const STATISTICS_TYPE_SESSION_KEY = 'statistics_type';

    private const DASHBOARD_MODULE = 'retail.dashboard';

    private const MASTER_ADMIN_ROLE_ID = 1;

    private const RESTOCK_REQUEST_DISPLAY_LIMIT = 100;

    public function __construct(
        private readonly BrandService $brandService,
        private readonly ChattingService $chattingService,
        private readonly CustomerService $customerService,
        private readonly DeliveryManService $deliveryManService,
        private readonly OrderService $orderService,
        private readonly RestockProductService $restockProductService,
        private readonly VendorService $vendorService,
        private readonly DashboardService $dashboardService,
        private readonly DashboardChartService $chartService,
        private readonly LedgerReportService $ledgerReportService,
        private readonly AdminDashboardBuilder $dashboardBuilder,
    ) {}

    public function index(?Request $request, ?string $type = null): View
    {
        if (empty(session(self::STATISTICS_TYPE_SESSION_KEY))) {
            session()->put(self::STATISTICS_TYPE_SESSION_KEY, AdminDashboardBuilder::DEFAULT_STATISTICS_TYPE);
        }

        $statisticsType = session(self::STATISTICS_TYPE_SESSION_KEY);

        if (! $this->canViewDashboard()) {
            return view('admin-views.system.dashboard', [
                'canViewDashboard' => false,
                'statisticsType' => $statisticsType,
            ]);
        }

        $charts = $this->chartService->getCachedAdminYearCharts();
        $platformBalances = $this->ledgerReportService->getAccountBalances(accountCodes: [
            LedgerAccount::INHOUSE_SALES,
            LedgerAccount::COMMISSION_REVENUE,
            LedgerAccount::SHIPPING_REVENUE,
            LedgerAccount::CUSTOMER_ORDER_PREPAYMENTS,
            LedgerAccount::TAX_PAYABLE,
        ]);

        $data = $this->dashboardBuilder->getOrderStatusFigures(statisticsType: $statisticsType) + $this->dashboardBuilder->getTopLists() + $this->dashboardBuilder->getTopVendors() + [
            'brand' => $this->brandService->count(),
            'inhouse_earning' => $platformBalances[LedgerAccount::INHOUSE_SALES],
            'commission_earned' => $platformBalances[LedgerAccount::COMMISSION_REVENUE],
            'delivery_charge_earned' => $platformBalances[LedgerAccount::SHIPPING_REVENUE],
            'pending_amount' => $platformBalances[LedgerAccount::CUSTOMER_ORDER_PREPAYMENTS],
            'total_tax_collected' => $platformBalances[LedgerAccount::TAX_PAYABLE],
            'getTotalCustomerCount' => $this->customerService->count(filters: [CustomerService::FILTER_EXCLUDE_WALKING_CUSTOMER => true]),
            'getTotalVendorCount' => $this->vendorService->count(),
            'getTotalDeliveryManCount' => $this->deliveryManService->count(filters: ['seller_id' => DeliveryManService::SELLER_ADMIN]),
        ];

        return view('admin-views.system.dashboard', [
            'data' => $data,
            'inHouseEarning' => $charts['inHouseEarning'],
            'vendorEarning' => $charts['vendorEarning'],
            'commissionEarn' => $charts['commissionEarn'],
            'inHouseOrderEarningArray' => $charts['inHouseOrderEarningArray'],
            'vendorOrderEarningArray' => $charts['vendorOrderEarningArray'],
            'label' => $this->dashboardService->getDateTypeData(dateType: OrderTransactionService::STATISTICS_YEAR)['keyRange'],
            'dateType' => OrderTransactionService::STATISTICS_YEAR,
            'canViewDashboard' => true,
            'statisticsType' => $statisticsType,
        ]);
    }

    public function getOrderStatus(OrderStatusRequest $request): JsonResponse
    {
        session()->put(self::STATISTICS_TYPE_SESSION_KEY, $request['statistics_type']);
        $data = $this->dashboardBuilder->getOrderStatusFigures(statisticsType: $request['statistics_type']);

        return response()->json(['view' => view('admin-views.partials._dashboard-order-status', compact('data'))->render()], 200);
    }

    public function getOrderStatistics(StatisticsRequest $request): JsonResponse
    {
        $dateType = $request['type'];
        $label = $this->dashboardService->getDateTypeData(dateType: $dateType)['keyRange'] ?? [];

        [$inHouseOrderEarningArray, $vendorOrderEarningArray] = $this->chartService->getCachedAdminOrderStatistics(dateType: $dateType);

        return response()->json([
            'view' => view('admin-views.system.partials.order-statistics', compact('inHouseOrderEarningArray', 'vendorOrderEarningArray', 'label', 'dateType'))->render(),
        ]);
    }

    public function getEarningStatistics(StatisticsRequest $request): JsonResponse
    {
        $dateType = $request['type'];
        $label = $this->dashboardService->getDateTypeData(dateType: $dateType)['keyRange'] ?? [];

        [$inHouseEarning, $vendorEarning, $commissionEarn] = $this->chartService->getCachedAdminEarningStatistics(dateType: $dateType);

        return response()->json([
            'view' => view('admin-views.system.partials.earning-statistics', compact('inHouseEarning', 'vendorEarning', 'commissionEarn', 'label', 'dateType'))->render(),
        ]);
    }

    public function getRealTimeActivities(): JsonResponse
    {
        $newOrderCount = $this->orderService->count(filters: ['checked' => 0]);
        $restockSummary = $this->restockProductService->getAuthorRestockSummary(addedBy: RestockProductService::ADDED_BY_IN_HOUSE, sellerId: null);

        $chattingFilters = [
            'admin_id' => ChattingService::ADMIN_THREAD_ID,
            'seen_by_admin' => 0,
            'notification_receiver' => ChattingService::TYPE_ADMIN,
            'seen_notification' => 0,
        ];
        $unseenMessageCount = $this->chattingService->count(filters: $chattingFilters);
        $this->chattingService->updateWhere(params: $chattingFilters, data: ['seen_notification' => 1]);

        return response()->json([
            'success' => 1,
            'new_order_count' => $newOrderCount,
            'restockProductCount' => $restockSummary['product_count'],
            'restockProduct' => $this->getRestockNotification(restockSummary: $restockSummary),
            'newMessagesExist' => $unseenMessageCount,
            'message' => $unseenMessageCount > 1 ? $unseenMessageCount.' '.translate('New Message') : translate('New Message'),
        ]);
    }

    private function canViewDashboard(): bool
    {
        $admin = auth('admin')->user();

        return $admin === null
            || $admin->admin_role_id == self::MASTER_ADMIN_ROLE_ID
            || Helpers::module_permission_check(self::DASHBOARD_MODULE);
    }

    private function getRestockNotification(array $restockSummary): array
    {
        $productCount = $restockSummary['product_count'];
        $route = route('admin.retail.products.request-restock-list');

        if ($productCount === 1) {
            $customerCount = $restockSummary['customer_count'];
            $product = $restockSummary['latest']?->product;

            return [
                'title' => $product?->name ?? '',
                'body' => $customerCount < self::RESTOCK_REQUEST_DISPLAY_LIMIT
                    ? translate('This product has').' '.$customerCount.' '.translate('Restock Request')
                    : translate('This product has').' 99+ '.translate('Restock Request'),
                'image' => getStorageImages(path: $product?->thumbnail_full_url ?? '', type: 'product'),
                'route' => $route,
            ];
        }

        if ($productCount > 1) {
            return [
                'title' => translate('Restock Request'),
                'body' => $productCount < self::RESTOCK_REQUEST_DISPLAY_LIMIT
                    ? ($productCount.' '.translate('Products have restock request'))
                    : ('99 +'.' '.translate('More products have restock request')),
                'image' => dynamicAsset(path: 'public/assets/back-end/img/icons/restock-request-icon.svg'),
                'route' => $route,
            ];
        }

        return [];
    }
}

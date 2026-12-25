<?php

namespace App\Http\Controllers\Vendor\Analytics;

use App\Enums\BusinessModule;
use App\Enums\DealExposureType;
use App\Enums\DealType;
use App\Enums\PromotionType;
use App\Events\AnalyticsModuleFiguresRequestedEvent;
use App\Http\Requests\Shared\Analytics\MarketingFilterRequest;
use App\Services\New\Analytics\CouponAnalyticsService;
use App\Services\New\Analytics\DealOfTheDayAnalyticsService;
use App\Services\New\Analytics\FlashDealAnalyticsService;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDailySummaryAnalyticsService;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\Analytics\StockClearanceProductAnalyticsService;
use App\Services\New\Analytics\StockClearanceSetupAnalyticsService;
use App\Services\New\Analytics\Vendor\VendorExpenseReportBuilder;
use App\Services\New\CouponService;
use App\Services\New\ProductService;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class PromotionController extends AnalyticsBaseController
{
    private const COUPON_PAGE_SIZE = 10;

    private const COUPON_BAR_TONES = ['navy', 'good', 'amber', 'bad', 'violet'];

    private const DEAL_FLASH = DealExposureType::FLASH;

    private const DEAL_FEATURED = DealExposureType::FEATURED;

    private const DEAL_OF_THE_DAY = DealExposureType::DEAL_OF_THE_DAY;

    private const DEAL_CLEARANCE = PromotionType::CLEARANCE;

    private const STATUS_RUNNING = 'running';

    private const STATUS_SCHEDULED = 'scheduled';

    private const STATUS_ENDED = 'ended';

    private const STATUS_INACTIVE = 'inactive';

    private const STATUS_PILLS = [
        self::STATUS_RUNNING => 'completed',
        self::STATUS_SCHEDULED => 'pending',
        self::STATUS_ENDED => 'cancelled',
        self::STATUS_INACTIVE => 'failed',
    ];

    private const CAMPAIGN_STATUS_APPROVED = 'approved';

    private const CAMPAIGN_STATUS_PENDING = 'pending';

    private const CAMPAIGN_STATUS_DENIED = 'denied';

    private const DATE_FORMAT = 'd M Y';

    public function __construct(
        private readonly OrderDailySummaryAnalyticsService $orderDailySummaryAnalyticsService,
        private readonly OrderAnalyticsService $orderAnalyticsService,
        private readonly OrderDetailAnalyticsService $orderDetailAnalyticsService,
        private readonly CouponAnalyticsService $couponAnalyticsService,
        private readonly ProductAnalyticsService $productAnalyticsService,
        private readonly FlashDealAnalyticsService $flashDealAnalyticsService,
        private readonly DealOfTheDayAnalyticsService $dealOfTheDayAnalyticsService,
        private readonly StockClearanceSetupAnalyticsService $stockClearanceSetupAnalyticsService,
        private readonly StockClearanceProductAnalyticsService $stockClearanceProductAnalyticsService,
        private readonly VendorExpenseReportBuilder $expenseReportBuilder,
    ) {}

    public function index(MarketingFilterRequest $request): View
    {
        $module = $request->businessModule();
        $period = $this->reportPeriod(request: $request);
        $filters = $this->reportFilters(request: $request, period: $period, module: $module);
        $sellerId = $this->sellerId();
        $usage = $this->orderAnalyticsService->getCouponUsageByCode(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId);
        $coupons = $this->couponAnalyticsService->getReportList(businessModule: $module, searchValue: $request->validated('search'), dataLimit: self::COUPON_PAGE_SIZE, page: $request->validated('page'), sellerId: $sellerId)->withQueryString();
        $productDiscountSummary = $this->orderDailySummaryAnalyticsService->getProductDiscountSummary(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId);
        $discountDepths = $this->orderDetailAnalyticsService->getProductDiscountByDepth(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId);
        $kpiFigures = $this->kpiFigures(period: $period, module: $module, productDiscount: $productDiscountSummary);

        return view('vendor-views.analytics.promotions', [
            'guide' => $this->guide(breakdowns: $this->promotionBreakdowns(figures: $kpiFigures, productDiscount: $productDiscountSummary, discountDepths: $discountDepths, caption: $period['label'])),
            'pageTitle' => translate('My promotions'),
            'pageSubtitle' => translate('Your coupons, product discounts and the deals and campaigns your products are in.'),
            'filterUrl' => route('vendor.analytics.promotions'),
            'filters' => $filters,
            'periodLabel' => $period['label'],
            'kpis' => $this->kpis(figures: $kpiFigures),
            'couponBars' => $this->couponBars(usage: $usage),
            'coupons' => $coupons,
            'couponRows' => $this->couponRows(coupons: $coupons->items(), usage: $usage),
            'productDiscounts' => $this->productDiscounts(period: $period, module: $module, summary: $productDiscountSummary, depths: $discountDepths),
            'deals' => $this->dealRows(period: $period, module: $module),
            'campaigns' => $this->campaignRows(period: $period, module: $module, modules: array_keys($filters['modules'])),
        ]);
    }

    private function kpiFigures(array $period, ?string $module, array $productDiscount): array
    {
        $sellerId = $this->sellerId();

        return [
            'promotional' => $this->orderAnalyticsService->getPromotionalOrderSummary(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId),
            'previousPromotional' => $this->orderAnalyticsService->getPromotionalOrderSummary(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module, sellerId: $sellerId),
            'sales' => $this->orderDailySummaryAnalyticsService->getSalesSummary(from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId),
            'funded' => $this->fundedDiscount(from: $period['start'], to: $period['end'], module: $module, lineDiscount: $productDiscount['discount']),
            'previousFunded' => $this->fundedDiscount(from: $period['previous_start'], to: $period['previous_end'], module: $module, lineDiscount: $this->orderDailySummaryAnalyticsService->getProductDiscountSummary(from: $period['previous_start'], to: $period['previous_end'], businessModule: $module, sellerId: $sellerId)['discount']),
            'lifecycle' => $this->couponAnalyticsService->getLifecycleCounts(at: Carbon::now(), businessModule: $module, sellerId: $sellerId),
        ];
    }

    private function kpis(array $figures): array
    {
        ['promotional' => $promotional, 'previousPromotional' => $previousPromotional, 'sales' => $sales, 'funded' => $funded, 'previousFunded' => $previousFunded, 'lifecycle' => $lifecycle] = $figures;

        return [
            ['label' => translate('Promotional orders'), 'icon' => 'fi-rr-shopping-bag', 'tone' => 'bad', 'value' => number_format($promotional['orders']), 'growth' => $this->growthBadge(current: $promotional['orders'], previous: $previousPromotional['orders']), 'note' => translate('Share of your orders: :percent%', ['percent' => number_format($this->sharePercent(part: $promotional['orders'], total: $sales['total_orders']), 1)])],
            ['label' => translate('Promotional sales'), 'icon' => 'fi-rr-dollar', 'tone' => 'navy', 'value' => $this->kpiMoney(usdAmount: $promotional['sales']), 'full_value' => $this->fullMoney(usdAmount: $promotional['sales']), 'growth' => $this->growthBadge(current: $promotional['sales'], previous: $previousPromotional['sales']), 'note' => translate('Share of your sales: :percent%', ['percent' => number_format($this->sharePercent(part: $promotional['sales'], total: $sales['total_sales']), 1)])],
            ['label' => translate('Discount you funded'), 'icon' => 'fi-rr-percentage', 'tone' => 'amber', 'value' => $this->kpiMoney(usdAmount: $funded['total']), 'full_value' => $this->fullMoney(usdAmount: $funded['total']), 'growth' => $this->growthBadge(current: $funded['total'], previous: $previousFunded['total'], higherIsBetter: false), 'note' => translate('Including :amount of free delivery you covered', ['amount' => $this->kpiMoney(usdAmount: $funded['free_delivery'])]), 'note_title' => translate('Including :amount of free delivery you covered', ['amount' => $this->fullMoney(usdAmount: $funded['free_delivery'])]), 'detail' => translate('Coupons, product discounts and free shipping')],
            ['label' => translate('Active coupons'), 'icon' => 'fi-rr-ticket', 'tone' => 'blue', 'value' => number_format($lifecycle['active']), 'growth' => null, 'note' => translate('Expired: :expired · Scheduled: :scheduled', ['expired' => number_format($lifecycle['ended']), 'scheduled' => number_format($lifecycle['scheduled'])])],
        ];
    }

    private function fundedDiscount(CarbonInterface $from, CarbonInterface $to, ?string $module, float $lineDiscount): array
    {
        return $this->expenseReportBuilder->fundedDiscount(sellerId: $this->sellerId(), from: $from, to: $to, module: $module, lineDiscount: $lineDiscount);
    }

    private function couponBars(array $usage): array
    {
        $top = $this->expenseReportBuilder->topCouponUsage(usage: $usage);
        $leader = max(array_column($top, 'orders') ?: [1]);
        $rows = [];

        foreach ($top as $code => $figures) {
            $rows[] = ['code' => $code, 'orders' => number_format($figures['orders']), 'bar' => $this->sharePercent(part: $figures['orders'], total: $leader), 'tone' => self::COUPON_BAR_TONES[count($rows)]];
        }

        return $rows;
    }

    private function couponRows(array $coupons, array $usage): array
    {
        $today = Carbon::today();

        return array_map(function (Model $coupon) use ($usage, $today): array {
            $figures = $usage[$coupon->code] ?? ['orders' => 0, 'sales' => 0.0, 'discount' => 0.0];

            return [
                'code' => $coupon->code,
                'title' => $coupon->title,
                'type' => $this->couponTypeLabel(coupon: $coupon),
                'discount' => $this->couponDiscountLabel(coupon: $coupon),
                'orders' => number_format($figures['orders']),
                'sales' => $this->fullMoney(usdAmount: $figures['sales']),
                'discount_given' => $this->fullMoney(usdAmount: $figures['discount']),
                'valid_until' => $coupon->expire_date ? Carbon::parse($coupon->expire_date)->format(self::DATE_FORMAT) : '—',
                'status' => match (true) {
                    (int) $coupon->status !== CouponService::STATUS_ACTIVE => ['failed', translate('Inactive')],
                    $coupon->start_date !== null && Carbon::parse($coupon->start_date)->gt($today) => ['pending', translate('Scheduled')],
                    $coupon->expire_date !== null && Carbon::parse($coupon->expire_date)->lt($today) => ['cancelled', translate('Expired')],
                    default => ['completed', translate('Active')],
                },
            ];
        }, $coupons);
    }

    private function couponTypeLabel(Model $coupon): string
    {
        return match (true) {
            $coupon->coupon_type === CouponService::TYPE_FREE_DELIVERY => translate('Free shipping'),
            $coupon->discount_type === CouponService::DISCOUNT_TYPE_PERCENTAGE => translate('Percentage'),
            default => translate('Flat'),
        };
    }

    private function couponDiscountLabel(Model $coupon): string
    {
        return match (true) {
            $coupon->coupon_type === CouponService::TYPE_FREE_DELIVERY => '—',
            $coupon->discount_type === CouponService::DISCOUNT_TYPE_PERCENTAGE => rtrim(rtrim(number_format((float) $coupon->discount, 2), '0'), '.').'%',
            default => $this->fullMoney(usdAmount: (float) $coupon->discount),
        };
    }

    private function productDiscounts(array $period, ?string $module, array $summary, array $depths): array
    {
        $sellerId = $this->sellerId();
        $discountedCounts = $this->productAnalyticsService->countDiscountedByType(businessModule: $module, sellerId: $sellerId);
        $depthLabels = $this->depthLabels();
        $typeLabels = [
            ProductService::DISCOUNT_TYPE_PERCENT => translate('Percentage discounts'),
            ProductService::DISCOUNT_TYPE_FLAT => translate('Flat discounts'),
        ];
        $rows = [];

        foreach ($depthLabels as $depth => $label) {
            $rows[] = $this->discountRow(label: $label, figures: $depths[$depth] ?? ['products' => 0, 'orders' => 0, 'discount' => 0.0, 'sales' => 0.0]);
        }

        foreach ($typeLabels as $type => $label) {
            $rows[] = $this->discountRow(label: $label, figures: $this->orderDetailAnalyticsService->getProductDiscountSummaryForDiscountType(discountType: $type, from: $period['start'], to: $period['end'], businessModule: $module, sellerId: $sellerId));
        }

        return [
            'summary' => $summary,
            'tiles' => [
                ['label' => translate('Discounted products'), 'value' => number_format(array_sum($discountedCounts)), 'tone' => ''],
                ['label' => translate('Discounted orders'), 'value' => number_format($summary['redeemed']), 'tone' => 'bo-text-good'],
                ['label' => translate('Discount you funded'), 'value' => $this->kpiMoney(usdAmount: $summary['discount']), 'full_value' => $this->fullMoney(usdAmount: $summary['discount']), 'tone' => 'bo-text-blue'],
            ],
            'rows' => $rows,
        ];
    }

    private function depthLabels(): array
    {
        return [
            OrderDetailAnalyticsService::DISCOUNT_DEPTH_SHALLOW => translate('Under 10%'),
            OrderDetailAnalyticsService::DISCOUNT_DEPTH_MEDIUM => '10–25%',
            OrderDetailAnalyticsService::DISCOUNT_DEPTH_DEEP => translate('Over 25%'),
        ];
    }

    private function discountRow(string $label, array $figures): array
    {
        return [
            'label' => $label,
            'products' => number_format($figures['products']),
            'orders' => number_format($figures['orders']),
            'sales' => $this->fullMoney(usdAmount: $figures['sales']),
            'discount' => $this->fullMoney(usdAmount: $figures['discount']),
        ];
    }

    private function dealRows(array $period, ?string $module): array
    {
        $sellerProductIds = $this->productAnalyticsService->getSellerProductIds(sellerId: $this->sellerId(), businessModule: $module);
        $now = Carbon::now();
        $typeLabels = [
            self::DEAL_FLASH => translate('Flash deal'),
            self::DEAL_FEATURED => translate('Featured deal'),
            self::DEAL_OF_THE_DAY => translate('Deal of the day'),
            self::DEAL_CLEARANCE => translate('Clearance sale'),
        ];
        $statusLabels = [
            self::STATUS_RUNNING => translate('Running'),
            self::STATUS_SCHEDULED => translate('Scheduled'),
            self::STATUS_ENDED => translate('Ended'),
            self::STATUS_INACTIVE => translate('Inactive'),
        ];
        $deals = [];

        foreach ([self::DEAL_FLASH => DealType::FLASH, self::DEAL_FEATURED => DealType::FEATURED] as $type => $dealType) {
            foreach ($this->flashDealAnalyticsService->getReportDeals(from: $period['start'], to: $period['end'], dealType: $dealType) as $deal) {
                $deals[] = ['id' => $deal['id'], 'title' => $deal['title'], 'type' => $type, 'product_ids' => $deal['product_ids'], 'start' => $deal['start'], 'end' => $deal['end'], 'status' => $this->lifecycleStatus(isOn: $deal['is_on'], start: $deal['start'], end: $deal['end'], now: $now)];
            }
        }

        foreach ($this->dealOfTheDayAnalyticsService->getReportDeals() as $deal) {
            $deals[] = ['id' => $deal['id'], 'title' => $deal['title'], 'type' => self::DEAL_OF_THE_DAY, 'product_ids' => $deal['product_ids'], 'start' => null, 'end' => null, 'status' => $deal['is_on'] ? self::STATUS_RUNNING : self::STATUS_INACTIVE];
        }

        $setups = $this->stockClearanceSetupAnalyticsService->getReportSetups(from: $period['start'], to: $period['end']);
        $setupProductIds = $this->stockClearanceProductAnalyticsService->getProductIdsBySetup(setupIds: array_column($setups, 'id'));

        foreach ($setups as $setup) {
            $deals[] = ['id' => $setup['id'], 'title' => $setup['is_admin'] ? translate('Marketplace clearance sale') : translate('Your clearance sale'), 'type' => self::DEAL_CLEARANCE, 'product_ids' => $setupProductIds[$setup['id']] ?? [], 'start' => $setup['start'], 'end' => $setup['end'], 'status' => $this->lifecycleStatus(isOn: $setup['is_on'], start: $setup['start'], end: $setup['end'], now: $now)];
        }

        $rows = [];
        $figures = $this->attributedFigures(period: $period, module: $module);
        $isSellerProduct = array_fill_keys($sellerProductIds, true);

        foreach ($deals as $deal) {
            $enrolled = count(array_filter(array_unique($deal['product_ids']), fn (mixed $productId): bool => isset($isSellerProduct[$productId])));

            if ($enrolled === 0) {
                continue;
            }

            $dealFigures = $figures[$deal['type'].':'.$deal['id']] ?? ['orders' => 0, 'sales' => 0.0, 'discount' => 0.0];
            $perDiscountDollar = $dealFigures['discount'] > 0 ? $dealFigures['sales'] / $dealFigures['discount'] : null;

            $rows[] = [
                'title' => $deal['title'],
                'type' => $typeLabels[$deal['type']],
                'products' => number_format($enrolled),
                'orders_count' => (int) $dealFigures['orders'],
                'sales_amount' => (float) $dealFigures['sales'],
                'orders' => number_format($dealFigures['orders']),
                'sales' => $this->fullMoney(usdAmount: $dealFigures['sales']),
                'sales_per_discount' => $perDiscountDollar === null ? '—' : $this->salesPerDiscountLabel(ratio: $perDiscountDollar),
                'start' => $deal['start']?->format(self::DATE_FORMAT) ?? '—',
                'end' => $deal['end']?->format(self::DATE_FORMAT) ?? '—',
                'status' => [self::STATUS_PILLS[$deal['status']], $statusLabels[$deal['status']]],
            ];
        }

        usort($rows, fn (array $first, array $second): int => [$second['sales_amount'], $second['orders_count']] <=> [$first['sales_amount'], $first['orders_count']]);

        return $rows;
    }

    private function salesPerDiscountLabel(float $ratio): string
    {
        return translate(':amount per :unit discount', [
            'amount' => setCurrencySymbol(amount: $ratio, currencyCode: getCurrencyCode()),
            'unit' => setCurrencySymbol(amount: 1, currencyCode: getCurrencyCode()),
        ]);
    }

    private function attributedFigures(array $period, ?string $module): array
    {
        $figures = [];

        foreach ([OrderDetailAnalyticsService::ATTRIBUTION_DEAL, OrderDetailAnalyticsService::ATTRIBUTION_PROMOTION] as $dimension) {
            $figures += $this->orderDetailAnalyticsService->getAttributionBreakdown(from: $period['start'], to: $period['end'], dimension: $dimension, businessModule: $module, sellerId: $this->sellerId());
        }

        return $figures;
    }

    private function lifecycleStatus(bool $isOn, ?CarbonInterface $start, ?CarbonInterface $end, CarbonInterface $now): string
    {
        return match (true) {
            ! $isOn => self::STATUS_INACTIVE,
            $start !== null && $start->gt($now) => self::STATUS_SCHEDULED,
            $end !== null && $end->lt($now) => self::STATUS_ENDED,
            default => self::STATUS_RUNNING,
        };
    }

    private function campaignRows(array $period, ?string $module, array $modules): ?array
    {
        if (! in_array(BusinessModule::WHOLESALE, $modules, true) || ($module !== null && $module !== BusinessModule::WHOLESALE)) {
            return null;
        }

        $figures = $this->moduleFigures(period: $period, module: BusinessModule::WHOLESALE, needsCampaigns: true)->figures[AnalyticsModuleFiguresRequestedEvent::FIGURES_WHOLESALE]['seller_campaigns'] ?? null;

        if ($figures === null) {
            return null;
        }

        $totals = $this->orderDetailAnalyticsService->getCampaignTotalsById(from: $period['start'], to: $period['end'], businessModule: BusinessModule::WHOLESALE, sellerId: $this->sellerId());
        $statuses = [
            self::CAMPAIGN_STATUS_APPROVED => ['completed', translate('Joined')],
            self::CAMPAIGN_STATUS_PENDING => ['pending', translate('Pending approval')],
            self::CAMPAIGN_STATUS_DENIED => ['cancelled', translate('Denied')],
        ];

        return [
            'rows' => array_map(fn (array $campaign): array => [
                'title' => $campaign['title'],
                'orders' => number_format($totals[$campaign['id'] ?? 0]['orders'] ?? 0),
                'sales' => $this->fullMoney(usdAmount: $totals[$campaign['id'] ?? 0]['sales'] ?? 0.0),
                'start' => $campaign['start_date'] !== '' ? Carbon::parse($campaign['start_date'])->format(self::DATE_FORMAT) : '—',
                'end' => $campaign['end_date'] !== '' ? Carbon::parse($campaign['end_date'])->format(self::DATE_FORMAT) : '—',
                'products' => number_format($campaign['products']),
                'status' => $statuses[$campaign['status']] ?? ['failed', $campaign['status']],
            ], $figures),
            'products' => array_sum(array_column($figures, 'products')),
        ];
    }

    private function promotionBreakdowns(array $figures, array $productDiscount, array $discountDepths, string $caption): array
    {
        $funded = $figures['funded'];
        $totalSales = (float) $figures['sales']['total_sales'];
        $promotionalSales = (float) $figures['promotional']['sales'];
        $depthLines = [];
        $fundedLabels = $this->expenseReportBuilder->typeLabels();

        foreach ($this->depthLabels() as $depth => $label) {
            $depthLines[] = $this->guideLine(label: $label, value: (float) ($discountDepths[$depth]['discount'] ?? 0), operator: $depthLines === [] ? '' : self::GUIDE_PLUS);
        }

        $depthLines[] = $this->guideRemainder(label: translate('Other item discounts'), total: (float) $productDiscount['discount'], sumOfParts: (float) array_sum(array_column($discountDepths, 'discount')));

        return [
            $this->guideBreakdown(
                title: translate('How the discount you funded is made up'),
                caption: $caption,
                lines: [
                    $this->guideLine(label: $fundedLabels[VendorExpenseReportBuilder::TYPE_COUPON], value: $funded['coupon'], operator: ''),
                    $this->guideLine(label: $fundedLabels[VendorExpenseReportBuilder::TYPE_EXTRA], value: $funded['extra']),
                    $this->guideLine(label: $fundedLabels[VendorExpenseReportBuilder::TYPE_FREE_DELIVERY], value: (float) $funded['free_delivery']),
                    $this->guideLine(label: $fundedLabels[VendorExpenseReportBuilder::TYPE_ITEM], value: (float) $funded['items']),
                ],
                totalLabel: translate('Discount you funded'),
                total: (float) $funded['total'],
            ),
            $this->guideBreakdown(
                title: translate('How item discounts split by depth'),
                caption: $caption,
                lines: $depthLines,
                totalLabel: translate('Item discounts'),
                total: (float) $productDiscount['discount'],
            ),
            $this->guideBreakdown(
                title: translate('How your sales split by promotion'),
                caption: $caption,
                lines: [
                    $this->guideLine(label: translate('Promotional sales'), value: $promotionalSales, operator: ''),
                    $this->guideLine(label: translate('Sales without a promotion'), value: $totalSales - $promotionalSales),
                ],
                totalLabel: translate('Your sales'),
                total: $totalSales,
            ),
        ];
    }

    private function guide(array $breakdowns): array
    {
        return $this->guidePanel(breakdowns: $breakdowns, rows: [
            $this->guideRow(figure: translate('Promotional orders'), formula: translate('Your orders in the dates you picked that used a coupon, an extra discount or a product on discount. The note shows their share of all your orders. Example: 30 promotional orders out of 120 is 25%.'), note: translate('Free delivery coupons count too. Canceled, failed and returned orders are left out.')),
            $this->guideRow(figure: translate('Promotional sales'), formula: translate('What those promotional orders sold for after discounts, and their share of all your sales.')),
            $this->guideRow(figure: translate('Discount you funded'), formula: translate('Every discount paid out of your own pocket: coupons you created, extra discounts you gave, free delivery you covered and discounts on your products. Example: $40 in coupons, $10 free delivery and $50 product discounts give $100.'), note: translate('Discounts the marketplace paid for are not included.')),
            $this->guideRow(figure: translate('Active coupons'), formula: translate('Your coupons that are turned on and running today. Expired coupons have passed their end date; scheduled ones have not started yet.')),
            $this->guideRow(figure: translate('Product discounts'), formula: translate('Discounts set on your products and given on orders in your dates, with how many products, orders and sales they cover.')),
            $this->guideRow(figure: translate('Discount depth or type'), formula: translate('Depth is the discount as a share of the price before discount, grouped as under 10%, 10 to 25% and over 25%. Example: $15 off a $100 item is 15%, so it falls in 10 to 25%.'), note: translate('Percentage and flat follow each product\'s current discount type.')),
            $this->guideRow(figure: translate('Sales per discount dollar'), formula: translate('Sales from a deal divided by the discount given in it, shown as sales for every 1 of discount. Example: $500 of sales for $50 of discount reads $10.00 per $1.00 discount.')),
        ]);
    }
}

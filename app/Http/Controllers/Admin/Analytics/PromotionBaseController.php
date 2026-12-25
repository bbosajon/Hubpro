<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Enums\BusinessModule;
use App\Enums\DealExposureType;
use App\Enums\DealType;
use App\Enums\PromotionType;
use App\Events\AnalyticsModuleFiguresRequestedEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\Analytics\CouponAnalyticsService;
use App\Services\New\Analytics\DealOfTheDayAnalyticsService;
use App\Services\New\Analytics\FlashDealAnalyticsService;
use App\Services\New\Analytics\OrderAnalyticsService;
use App\Services\New\Analytics\OrderDetailAnalyticsService;
use App\Services\New\Analytics\OrderDiscountDailySummaryAnalyticsService;
use App\Services\New\Analytics\ProductAnalyticsService;
use App\Services\New\Analytics\ShopAnalyticsService;
use App\Services\New\Analytics\StockClearanceProductAnalyticsService;
use App\Services\New\Analytics\StockClearanceSetupAnalyticsService;
use App\Services\New\CouponService;
use App\Services\New\OrderService;
use App\Traits\AnalyticsPresentationTrait;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

abstract class PromotionBaseController extends Controller
{
    use AnalyticsPresentationTrait;

    protected const TYPE_FLASH = DealExposureType::FLASH;

    protected const TYPE_DEAL_OF_DAY = DealExposureType::DEAL_OF_THE_DAY;

    protected const TYPE_FEATURED = DealExposureType::FEATURED;

    protected const TYPE_CLEARANCE = PromotionType::CLEARANCE;

    protected const TYPE_CAMPAIGN = PromotionType::CAMPAIGN;

    protected const DEAL_EXPOSURE_TYPES = [self::TYPE_FLASH, self::TYPE_FEATURED, self::TYPE_DEAL_OF_DAY];

    protected const STATUS_ACTIVE = 'active';

    protected const STATUS_SCHEDULED = 'scheduled';

    protected const STATUS_EXPIRED = 'expired';

    protected const STATUS_INACTIVE = 'inactive';

    protected const DISCOUNT_PERCENTAGE = 'percentage';

    protected const DISCOUNT_FIXED = 'fixed';

    protected const DISCOUNT_FREE_SHIPPING = 'free_shipping';

    protected const DISCOUNT_TONES = [self::DISCOUNT_PERCENTAGE => 'retail', self::DISCOUNT_FIXED => 'violet', self::DISCOUNT_FREE_SHIPPING => 'good'];

    private const EXTRA_DISCOUNT_TYPES = [
        'percent' => self::DISCOUNT_PERCENTAGE,
        'amount' => self::DISCOUNT_FIXED,
        OrderAnalyticsService::EXTRA_DISCOUNT_TYPE_FREE_SHIPPING => self::DISCOUNT_FREE_SHIPPING,
    ];

    private const LINE_DISCOUNT_TYPES = [
        OrderDetailAnalyticsService::DISCOUNT_TYPE_PERCENT => self::DISCOUNT_PERCENTAGE,
        OrderDetailAnalyticsService::DISCOUNT_TYPE_FLAT => self::DISCOUNT_FIXED,
    ];

    public function __construct(
        protected readonly OrderAnalyticsService $orderAnalyticsService,
        protected readonly OrderDetailAnalyticsService $orderDetailAnalyticsService,
        protected readonly FlashDealAnalyticsService $flashDealAnalyticsService,
        protected readonly DealOfTheDayAnalyticsService $dealOfTheDayAnalyticsService,
        protected readonly StockClearanceSetupAnalyticsService $stockClearanceSetupAnalyticsService,
        protected readonly StockClearanceProductAnalyticsService $stockClearanceProductAnalyticsService,
        protected readonly ShopAnalyticsService $shopAnalyticsService,
        protected readonly CouponAnalyticsService $couponAnalyticsService,
        protected readonly OrderDiscountDailySummaryAnalyticsService $orderDiscountDailySummaryAnalyticsService,
        protected readonly ProductAnalyticsService $productAnalyticsService,
    ) {}

    protected function overviewExportFilters(FilterRequest $request, array $period): array
    {
        return [
            translate('Date range') => $period['label'],
            translate('Module') => $this->exportModuleLabel(module: $request->businessModule()),
            translate('Ownership') => $this->scopeLabels()[$request->scope()],
        ];
    }

    protected function promotionTypeLabels(): array
    {
        return [
            self::TYPE_FLASH => translate('Flash sale'),
            self::TYPE_DEAL_OF_DAY => translate('Deal of the day'),
            self::TYPE_FEATURED => translate('Featured deal'),
            self::TYPE_CLEARANCE => translate('Clearance sale'),
        ];
    }

    protected function promotionStatusLabels(): array
    {
        return [
            self::STATUS_ACTIVE => ['completed', translate('Active')],
            self::STATUS_SCHEDULED => ['pending', translate('Scheduled')],
            self::STATUS_EXPIRED => ['cancelled', translate('Expired')],
            self::STATUS_INACTIVE => ['failed', translate('Inactive')],
        ];
    }

    protected function promotions(CarbonInterface $from, CarbonInterface $to, ?string $module): array
    {
        if ($module !== null && $module !== BusinessModule::RETAIL) {
            return [];
        }

        $now = Carbon::now();
        $promotions = [];

        foreach ([self::TYPE_FLASH => DealType::FLASH, self::TYPE_FEATURED => DealType::FEATURED] as $type => $dealType) {
            foreach ($this->flashDealAnalyticsService->getReportDeals(from: $from, to: $to, dealType: $dealType) as $deal) {
                $promotions[] = $deal + ['type' => $type, 'is_in_house' => true, 'status' => $this->lifecycleStatus(isOn: $deal['is_on'], start: $deal['start'], end: $deal['end'], now: $now)];
            }
        }

        foreach ($this->dealOfTheDayAnalyticsService->getReportDeals() as $deal) {
            $promotions[] = $deal + ['type' => self::TYPE_DEAL_OF_DAY, 'is_in_house' => true, 'start' => null, 'end' => null, 'status' => $deal['is_on'] ? self::STATUS_ACTIVE : self::STATUS_INACTIVE];
        }

        $setups = $this->stockClearanceSetupAnalyticsService->getReportSetups(from: $from, to: $to);
        $productIds = $this->stockClearanceProductAnalyticsService->getProductIdsBySetup(setupIds: array_column($setups, 'id'));
        $shopNames = $this->shopAnalyticsService->getNamesByIds(ids: array_filter(array_column($setups, 'shop_id')));

        foreach ($setups as $setup) {
            $promotions[] = $setup + [
                'type' => self::TYPE_CLEARANCE,
                'is_in_house' => $setup['is_admin'],
                'title' => $setup['is_admin'] ? translate('In-house clearance sale') : translate(':store clearance sale', ['store' => $shopNames[$setup['shop_id']] ?? translate('Vendor')]),
                'product_ids' => $productIds[$setup['id']] ?? [],
                'status' => $this->lifecycleStatus(isOn: $setup['is_on'], start: $setup['start'], end: $setup['end'], now: $now),
            ];
        }

        return $promotions;
    }

    protected function countScheduledPromotions(?string $module, ?string $sellerIs): int
    {
        if ($module !== null && $module !== BusinessModule::RETAIL) {
            return 0;
        }

        $now = Carbon::now();
        $scheduled = $this->stockClearanceSetupAnalyticsService->countScheduled(at: $now, isAdmin: $sellerIs === null ? null : $sellerIs === OrderService::SELLER_IS_ADMIN);

        if ($sellerIs === OrderService::SELLER_IS_SELLER) {
            return $scheduled;
        }

        return $scheduled
            + $this->flashDealAnalyticsService->countScheduled(at: $now, dealType: DealType::FLASH)
            + $this->flashDealAnalyticsService->countScheduled(at: $now, dealType: DealType::FEATURED);
    }

    protected function ownedPromotions(array $promotions, ?string $sellerIs): array
    {
        if ($sellerIs === null) {
            return $promotions;
        }

        $isInHouse = $sellerIs === OrderService::SELLER_IS_ADMIN;

        return array_values(array_filter($promotions, fn (array $promotion): bool => $promotion['is_in_house'] === $isInHouse));
    }

    protected function attributionDimension(string $type): string
    {
        return in_array($type, self::DEAL_EXPOSURE_TYPES, true) ? OrderDetailAnalyticsService::ATTRIBUTION_DEAL : OrderDetailAnalyticsService::ATTRIBUTION_PROMOTION;
    }

    protected function typeTotals(string $type, CarbonInterface $from, CarbonInterface $to, ?string $module, ?string $sellerIs): array
    {
        return $this->orderDetailAnalyticsService->getAttributionTotals(from: $from, to: $to, dimension: $this->attributionDimension(type: $type), types: [$type], businessModule: $module, sellerIs: $sellerIs);
    }

    protected function dealTotals(CarbonInterface $from, CarbonInterface $to, ?string $module, ?string $sellerIs): array
    {
        return $this->orderDetailAnalyticsService->getAttributionUnionTotals(from: $from, to: $to, dealTypes: self::DEAL_EXPOSURE_TYPES, promotionTypes: [self::TYPE_CLEARANCE], businessModule: $module, sellerIs: $sellerIs);
    }

    protected function attributedFigures(CarbonInterface $from, CarbonInterface $to, ?string $module, ?string $sellerIs): array
    {
        $figures = [];

        foreach ([OrderDetailAnalyticsService::ATTRIBUTION_DEAL, OrderDetailAnalyticsService::ATTRIBUTION_PROMOTION] as $dimension) {
            $figures += $this->orderDetailAnalyticsService->getAttributionBreakdown(from: $from, to: $to, dimension: $dimension, businessModule: $module, sellerIs: $sellerIs);
        }

        return $figures;
    }

    protected function promotionTypeRows(CarbonInterface $from, CarbonInterface $to, ?string $module, ?string $sellerIs): array
    {
        $labels = [
            PromotionType::PRODUCT_DISCOUNT => translate('Product discount'),
            PromotionType::CLEARANCE => translate('Clearance sale'),
            PromotionType::CAMPAIGN => translate('Wholesale campaign'),
        ];
        $figuresByType = [];

        foreach ($labels as $type => $label) {
            $figuresByType[$label] = $this->orderDetailAnalyticsService->getAttributionTotals(from: $from, to: $to, dimension: OrderDetailAnalyticsService::ATTRIBUTION_PROMOTION, types: [$type], businessModule: $module, sellerIs: $sellerIs);
        }

        $figuresByType[translate('Not attributed')] = $this->orderDetailAnalyticsService->getUnattributedDiscountTotals(from: $from, to: $to, businessModule: $module, sellerIs: $sellerIs);
        $totalDiscount = array_sum(array_column($figuresByType, 'discount'));

        return array_map(function (string $label, array $figures) use ($totalDiscount): array {
            $perDiscountDollar = $this->salesPerDiscountDollar(sales: $figures['sales'], discount: $figures['discount']);

            return [
                'label' => $label,
                'orders' => number_format($figures['orders']),
                'units' => number_format($figures['units']),
                'customers' => number_format($figures['customers']),
                'discount' => $this->fullMoney(usdAmount: $figures['discount']),
                'sales' => $this->fullMoney(usdAmount: $figures['sales']),
                'share' => $this->sharePercent(part: $figures['discount'], total: $totalDiscount),
                'sales_per_discount' => $perDiscountDollar === null ? '—' : number_format($perDiscountDollar, 2),
            ];
        }, array_keys($figuresByType), $figuresByType);
    }

    protected function salesPerDiscountDollar(float $sales, float $discount): ?float
    {
        return $discount > 0 ? $sales / $discount : null;
    }

    protected function campaignFigures(array $period, ?string $module, ?string $sellerIs): ?array
    {
        $event = new AnalyticsModuleFiguresRequestedEvent(
            from: $period['start'],
            to: $period['end'],
            previousFrom: $period['previous_start'],
            previousTo: $period['previous_end'],
            businessModule: $module,
            needsLegacyMoney: false,
            needsCampaigns: true,
        );
        event($event);

        $campaigns = $event->figures[AnalyticsModuleFiguresRequestedEvent::FIGURES_WHOLESALE]['campaigns'] ?? null;

        if ($campaigns === null || $sellerIs !== OrderService::SELLER_IS_SELLER) {
            return $campaigns;
        }

        return ['lifecycle' => array_map(fn (): int => 0, $campaigns['lifecycle']), 'created' => 0, 'previous_created' => 0];
    }

    protected function discountTypeLabels(): array
    {
        return [
            self::DISCOUNT_PERCENTAGE => translate('Percentage'),
            self::DISCOUNT_FIXED => translate('Fixed amount'),
            self::DISCOUNT_FREE_SHIPPING => translate('Free shipping'),
        ];
    }

    protected function lineDiscountType(?string $kind): string
    {
        return self::LINE_DISCOUNT_TYPES[$kind] ?? self::DISCOUNT_FIXED;
    }

    protected function freeDeliveryCouponCodes(?string $module): array
    {
        return $this->couponAnalyticsService->getCodesByType(couponType: CouponService::TYPE_FREE_DELIVERY, businessModule: $module);
    }

    protected function discountFigures(CarbonInterface $from, CarbonInterface $to, ?string $module, ?string $sellerIs): array
    {
        $types = array_fill_keys(array_keys($this->discountTypeLabels()), ['orders' => 0, 'discount' => 0.0, 'sales' => 0.0]);
        $freeDeliveryCodes = $this->freeDeliveryCouponCodes(module: $module);
        $sources = [
            [$this->orderDiscountDailySummaryAnalyticsService->getProductDiscountByType(from: $from, to: $to, businessModule: $module, sellerIs: $sellerIs), self::LINE_DISCOUNT_TYPES],
            [$this->orderAnalyticsService->getExtraDiscountByType(from: $from, to: $to, businessModule: $module, sellerIs: $sellerIs), self::EXTRA_DISCOUNT_TYPES],
        ];
        $types[self::DISCOUNT_FREE_SHIPPING] = $this->orderAnalyticsService->getCouponDiscountTotals(from: $from, to: $to, couponCodes: $freeDeliveryCodes, businessModule: $module, sellerIs: $sellerIs);

        foreach ($sources as [$rows, $map]) {
            foreach ($rows as $kind => $figures) {
                $type = $map[$kind] ?? self::DISCOUNT_FIXED;
                foreach (['orders', 'discount', 'sales'] as $key) {
                    $types[$type][$key] += $figures[$key];
                }
            }
        }

        $orders = $this->orderAnalyticsService->getDiscountedOrderSummary(from: $from, to: $to, businessModule: $module, couponCodes: $freeDeliveryCodes, sellerIs: $sellerIs);

        return ['types' => $types, 'discount' => array_sum(array_column($types, 'discount')), 'orders' => $orders['orders'], 'sales' => $orders['sales']];
    }

    private function lifecycleStatus(bool $isOn, ?CarbonInterface $start, ?CarbonInterface $end, CarbonInterface $now): string
    {
        return match (true) {
            ! $isOn => self::STATUS_INACTIVE,
            $start !== null && $start->gt($now) => self::STATUS_SCHEDULED,
            $end !== null && $end->lt($now) => self::STATUS_EXPIRED,
            default => self::STATUS_ACTIVE,
        };
    }
}

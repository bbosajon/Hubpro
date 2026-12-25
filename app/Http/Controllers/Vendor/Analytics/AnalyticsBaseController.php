<?php

namespace App\Http\Controllers\Vendor\Analytics;

use App\Enums\BusinessModule;
use App\Events\AnalyticsModuleFiguresRequestedEvent;
use App\Http\Controllers\Controller;
use App\Services\New\Analytics\Vendor\VendorReportFigureBuilder;
use App\Services\New\Analytics\Vendor\VendorTaxReportBuilder;
use App\Services\New\ProductService;
use App\Traits\AnalyticsPresentationTrait;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Route;

abstract class AnalyticsBaseController extends Controller
{
    use AnalyticsPresentationTrait;

    public const SOURCE_LEDGER = VendorReportFigureBuilder::SOURCE_LEDGER;

    public const SOURCE_LEGACY = VendorReportFigureBuilder::SOURCE_LEGACY;

    public const STATUS_BUCKET_DELIVERED = VendorReportFigureBuilder::STATUS_BUCKET_DELIVERED;

    public const STATUS_BUCKET_IN_PROGRESS = VendorReportFigureBuilder::STATUS_BUCKET_IN_PROGRESS;

    public const STATUS_BUCKET_PENDING = VendorReportFigureBuilder::STATUS_BUCKET_PENDING;

    public const STATUS_BUCKET_CANCELED = VendorReportFigureBuilder::STATUS_BUCKET_CANCELED;

    public const STATUS_BUCKET_RETURNED = VendorReportFigureBuilder::STATUS_BUCKET_RETURNED;

    public const STATUS_BUCKET_FAILED = VendorReportFigureBuilder::STATUS_BUCKET_FAILED;

    public const WORK_LIST_PENDING_ORDERS = 'pending_orders';

    public const WORK_LIST_PRODUCTS_IN_REVIEW = 'products_in_review';

    public const WORK_LIST_REFUND_REQUESTS = 'refund_requests';

    public const WORK_LIST_LOW_STOCK = 'low_stock';

    public const WORK_LIST_OUT_OF_STOCK = 'out_of_stock';

    protected function sellerId(): int
    {
        return (int) auth('seller')->id();
    }

    protected function workListUrls(?string $module): array
    {
        if ($module === null) {
            return array_fill_keys([self::WORK_LIST_PENDING_ORDERS, self::WORK_LIST_PRODUCTS_IN_REVIEW, self::WORK_LIST_REFUND_REQUESTS, self::WORK_LIST_LOW_STOCK, self::WORK_LIST_OUT_OF_STOCK], null);
        }

        if ($module === BusinessModule::WHOLESALE && Route::has('vendor.wholesale.orders.list')) {
            return [
                self::WORK_LIST_PENDING_ORDERS => route('vendor.wholesale.orders.list', ['status' => 'pending']),
                self::WORK_LIST_PRODUCTS_IN_REVIEW => route('vendor.wholesale.products.list', [ProductService::REQUEST_STATE_NEW]),
                self::WORK_LIST_REFUND_REQUESTS => route('vendor.wholesale.refund.list', ['pending']),
                self::WORK_LIST_LOW_STOCK => route('vendor.wholesale.products.stock-limit-list'),
                self::WORK_LIST_OUT_OF_STOCK => route('vendor.wholesale.products.stock-limit-list', ['sortOrderQty' => 'quantity_asc']),
            ];
        }

        $retailUrls = [
            self::WORK_LIST_PENDING_ORDERS => route('vendor.retail.orders.list', ['status' => 'pending']),
            self::WORK_LIST_PRODUCTS_IN_REVIEW => route('vendor.retail.products.list', ['type' => 'new-request']),
            self::WORK_LIST_REFUND_REQUESTS => route('vendor.retail.refund.index', ['pending']),
            self::WORK_LIST_LOW_STOCK => route('vendor.retail.products.stock-limit-list'),
            self::WORK_LIST_OUT_OF_STOCK => route('vendor.retail.products.stock-limit-list', ['sortOrderQty' => 'quantity_asc']),
        ];

        if ($module === BusinessModule::AUCTION && Route::has('vendor.auction.products.list')) {
            $retailUrls[self::WORK_LIST_PRODUCTS_IN_REVIEW] = route('vendor.auction.products.list', ['status' => 'request', 'request_status' => 'pending']);
        }

        return $retailUrls;
    }

    protected function auctionUnsoldRateTiles(array $statusCounts): array
    {
        $rates = $this->auctionOrderRates(statusCounts: $this->auctionCountsWithoutCanceled(statusCounts: $statusCounts));

        return [
            ['label' => translate('Auction unsold rate'), 'value' => number_format($rates['unsold']['rate'], 1).'%', 'title' => translate('Unsold auctions: :count', ['count' => number_format($rates['unsold']['orders'])]), 'alert' => $rates['unsold']['orders'] > 0],
        ];
    }

    protected function moduleFigures(array $period, ?string $module, bool $needsCampaigns = false, bool $needsTax = false): AnalyticsModuleFiguresRequestedEvent
    {
        return $this->figureBuilder()->moduleFigures(sellerId: $this->sellerId(), period: $period, module: $module, needsCampaigns: $needsCampaigns, needsTax: $needsTax);
    }

    protected function auctionFigures(AnalyticsModuleFiguresRequestedEvent $event): ?array
    {
        return $this->figureBuilder()->auctionFigures(event: $event);
    }

    protected function settledTax(AnalyticsModuleFiguresRequestedEvent $event, array $period, ?string $module): array
    {
        return app(VendorTaxReportBuilder::class)->settledTax(sellerId: $this->sellerId(), event: $event, period: $period, module: $module);
    }

    protected function statusBuckets(array $statusCounts): array
    {
        return $this->figureBuilder()->statusBuckets(statusCounts: $statusCounts);
    }

    protected function earningFigures(CarbonInterface $from, CarbonInterface $to, ?string $module): array
    {
        return $this->figureBuilder()->earningFigures(sellerId: $this->sellerId(), from: $from, to: $to, module: $module);
    }

    protected function earningsBreakdown(array $figures, string $caption): array
    {
        $components = $figures['components'];

        return $this->guideBreakdown(
            title: translate('How my earnings are made up'),
            lines: [
                $this->guideLine(label: translate('Item sales'), value: $components['goods'], operator: ''),
                $this->guideLine(label: translate('Coupons you carried'), value: $components['coupon'], operator: self::GUIDE_MINUS, isOptional: true),
                $this->guideLine(label: translate('Your own discounts'), value: $components['owner_discount'], operator: self::GUIDE_MINUS, isOptional: true),
                $this->guideLine(label: translate('Free delivery you covered'), value: $components['free_delivery'], operator: self::GUIDE_MINUS, isOptional: true),
                $this->guideLine(label: translate('Referral discounts'), value: $components['referral'], operator: self::GUIDE_MINUS, isOptional: true),
                $this->guideLine(label: translate('Commission'), value: $components['commission'], operator: self::GUIDE_MINUS),
                $this->guideLine(label: translate('Delivery charges'), value: $components['shipping'], isOptional: true),
                $this->guideLine(label: translate('Refunds'), value: $components['refunds'], operator: self::GUIDE_MINUS, isOptional: true),
                $this->guideLine(label: translate('Auction sales'), value: (float) ($components['auction_sales'] ?? 0), isOptional: true),
                $this->guideLine(label: translate('Auction commission'), value: (float) ($components['auction_commission'] ?? 0), operator: self::GUIDE_MINUS, isOptional: true),
                $this->guideLine(label: translate('Earnings before tax'), value: $figures['earnings'] - $components['tax'], operator: '', isSubtotal: true),
                $this->guideLine(label: translate('Tax'), value: $components['tax'], isOptional: true),
            ],
            totalLabel: translate('My earnings'),
            total: $figures['earnings'],
            caption: $caption,
        );
    }

    protected function statusCountBreakdown(array $statusCounts, array $statusBuckets, string $caption, string $totalLabel): array
    {
        $lines = [];

        foreach ($statusBuckets['buckets'] as $bucket) {
            $lines[] = $this->guideLine(label: $bucket['label'], value: (float) $bucket['count'], operator: $lines === [] ? '' : self::GUIDE_PLUS, isMoney: false);
        }

        $lines[] = $this->guideRemainder(label: translate('Other statuses'), total: (float) array_sum($statusCounts), sumOfParts: (float) array_sum(array_column($statusBuckets['buckets'], 'count')), isMoney: false);

        return $this->guideBreakdown(
            title: translate('How orders are counted'),
            lines: $lines,
            totalLabel: $totalLabel,
            total: (float) array_sum($statusCounts),
            isMoney: false,
            caption: $caption,
        );
    }

    protected function headlineWithTitles(array $headline, array $series, array $moneyTabs): array
    {
        foreach (array_keys($headline) as $tab) {
            $headline[$tab]['title'] = in_array($tab, $moneyTabs, true)
                ? setCurrencySymbol(amount: array_sum(array_filter($series[$tab]['current'] ?? [], fn (mixed $value): bool => $value !== null)), currencyCode: getCurrencyCode())
                : null;
        }

        return $headline;
    }

    protected function moneyGrowthTitle(float $current, float $previous): ?string
    {
        return $this->growthPercent(current: $current, previous: $previous) === null
            ? ($current > 0 ? '+' : '').$this->fullMoney(usdAmount: $current)
            : null;
    }

    protected function bucketsWithFullValues(array $buckets): array
    {
        return array_map(fn (array $bucket): array => $bucket + ['full_value' => number_format($bucket['count'])], $buckets);
    }

    protected function earningTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $module): array
    {
        return $this->figureBuilder()->earningTrend(sellerId: $this->sellerId(), from: $from, to: $to, interval: $interval, module: $module);
    }

    protected function figureBuilder(): VendorReportFigureBuilder
    {
        return app(VendorReportFigureBuilder::class);
    }
}

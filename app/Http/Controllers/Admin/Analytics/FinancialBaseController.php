<?php

namespace App\Http\Controllers\Admin\Analytics;

use App\Enums\BusinessModule;
use App\Enums\LedgerAccount;
use App\Events\AnalyticsModuleFiguresRequestedEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Services\New\EarningReportService;
use App\Services\New\ExpenseTransactionReportService;
use App\Services\New\Ledger\LedgerDailySummaryService;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\Ledger\LedgerReportService;
use App\Services\New\OrderService;
use App\Services\New\RefundRequestService;
use App\Traits\AnalyticsPresentationTrait;
use Carbon\CarbonInterface;

abstract class FinancialBaseController extends Controller
{
    use AnalyticsPresentationTrait;

    protected const SOURCE_LEDGER = 'ledger';

    protected const SOURCE_LEGACY = 'legacy';

    private const LEGACY_DATE_TYPE = 'custom_date';

    private const EARNING_SOURCES = [
        LedgerAccount::COMMISSION_REVENUE => 'commission',
        LedgerAccount::INHOUSE_SALES => 'inhouse',
        LedgerAccount::SHIPPING_REVENUE => 'delivery',
        LedgerAccount::SUBSCRIPTION_REVENUE => 'subscription',
        LedgerAccount::AUCTION_COMMISSION_REVENUE => 'commission',
        LedgerAccount::AUCTION_ENTRY_FEE_REVENUE => 'auction',
    ];

    private const EXPENSE_TYPES = [
        LedgerAccount::PLATFORM_COUPON_DISCOUNTS => 'marketing',
        LedgerAccount::FREE_DELIVERY_SUBSIDY => 'marketing',
        LedgerAccount::REFERRAL_DISCOUNT => 'marketing',
        LedgerAccount::WALLET_TOPUP_BONUS => 'marketing',
        LedgerAccount::REFERRAL_EARNINGS => 'marketing',
        LedgerAccount::LOYALTY_POINT_CONVERSIONS => 'marketing',
        LedgerAccount::DELIVERY_MAN_CHARGES => 'delivery',
        '5210' => 'delivery',
        LedgerAccount::WALLET_ADJUSTMENTS => 'adjustment',
        '5910' => 'adjustment',
    ];

    public function __construct(
        protected readonly LedgerPostingService $ledgerPostingService,
        protected readonly LedgerReportService $ledgerReportService,
        protected readonly EarningReportService $earningReportService,
        protected readonly ExpenseTransactionReportService $expenseTransactionReportService,
        protected readonly OrderService $orderService,
        protected readonly RefundRequestService $refundRequestService,
        protected readonly LedgerDailySummaryService $ledgerDailySummaryService,
    ) {}

    protected function ownerScope(FilterRequest $request): ?array
    {
        $sellerIs = $this->scopeSellerIs(scope: $request->scope());

        if ($sellerIs === null) {
            return null;
        }

        return $this->ledgerOwnerScope(scope: $request->scope(), sources: [
            LedgerReportService::OWNER_SOURCE_ORDER => $this->orderService->getSellerIsIdQuery(sellerIs: $sellerIs),
            LedgerReportService::OWNER_SOURCE_REFUND => $this->refundRequestService->getOrderSellerIsIdQuery(sellerIs: $sellerIs),
        ]);
    }

    protected function ledgerScopeFilter(FilterRequest $request, string $source): ?array
    {
        return $source === self::SOURCE_LEDGER ? $this->scopeFilter(request: $request) : null;
    }

    protected function moneyFigures(array $period, ?string $module, ?array $ownerScope = null): array
    {
        if ($this->ledgerPostingService->hasJournalsBetween(from: $period['previous_start'], to: $period['end'], businessModule: $module)) {
            return [
                'source' => self::SOURCE_LEDGER,
                'current' => $this->ledgerWindow(from: $period['start'], to: $period['end'], module: $module, ownerScope: $ownerScope),
                'previous' => $this->ledgerWindow(from: $period['previous_start'], to: $period['previous_end'], module: $module, ownerScope: $ownerScope),
            ];
        }

        $event = new AnalyticsModuleFiguresRequestedEvent(
            from: $period['start'],
            to: $period['end'],
            previousFrom: $period['previous_start'],
            previousTo: $period['previous_end'],
            businessModule: $module,
            needsLegacyMoney: true,
        );
        event($event);
        $wholesale = $event->figures[AnalyticsModuleFiguresRequestedEvent::FIGURES_WHOLESALE]['legacy_money'] ?? null;
        $includesRetail = $module === null || $module === BusinessModule::RETAIL;

        return [
            'source' => self::SOURCE_LEGACY,
            'current' => $this->legacyWindow(from: $period['start'], to: $period['end'], includesRetail: $includesRetail, wholesale: $wholesale['current'] ?? null),
            'previous' => $this->legacyWindow(from: $period['previous_start'], to: $period['previous_end'], includesRetail: $includesRetail, wholesale: $wholesale['previous'] ?? null),
        ];
    }

    protected function moneyTrend(array $period, ?string $module, string $source, ?array $ownerScope = null): array
    {
        if ($source !== self::SOURCE_LEDGER) {
            return ['current' => [], 'previous' => []];
        }

        return [
            'current' => $this->ledgerIncomeTrend(from: $period['start'], to: $period['end'], interval: $period['interval'], module: $module, ownerScope: $ownerScope),
            'previous' => $this->ledgerIncomeTrend(from: $period['previous_start'], to: $period['previous_end'], interval: $period['interval'], module: $module, ownerScope: $ownerScope),
        ];
    }

    protected function ledgerIncomeTrend(CarbonInterface $from, CarbonInterface $to, string $interval, ?string $module, ?array $ownerScope = null): array
    {
        return $ownerScope === null
            ? $this->ledgerDailySummaryService->getIncomeTrend(from: $from, to: $to, interval: $interval, businessModule: $module)
            : $this->ledgerReportService->getIncomeTrend(from: $from, to: $to, interval: $interval, businessModule: $module, ownerScope: $ownerScope);
    }

    protected function earningSourceLabels(): array
    {
        return [
            'commission' => translate('Commission'),
            'inhouse' => translate('In-house sales'),
            'delivery' => translate('Delivery charges'),
            'subscription' => translate('Subscription fees'),
            'auction' => translate('Auction entry fees'),
            'wholesale' => translate('Wholesale earnings'),
        ];
    }

    protected function expenseTypeLabels(): array
    {
        return [
            'marketing' => translate('Marketing and promotion costs'),
            'delivery' => translate('Deliveryman incentives and courier fees'),
            'adjustment' => translate('Wallet adjustments'),
            'wholesale' => translate('Wholesale expenses'),
        ];
    }

    protected function moneyBreakdowns(array $window, string $caption): array
    {
        return [
            $this->earningsBreakdown(window: $window, caption: $caption),
            $this->expensesBreakdown(window: $window, caption: $caption),
            $this->profitBreakdown(window: $window, caption: $caption),
        ];
    }

    protected function earningsBreakdown(array $window, string $caption, ?string $title = null, ?string $totalLabel = null): array
    {
        return $this->guideBreakdown(
            title: $title ?? translate('How earnings are made up'),
            caption: $caption,
            lines: [
                ...$this->keyedLines(values: $window['sources'], labels: $this->earningSourceLabels()),
                $this->guideRemainder(label: translate('Other earnings'), total: $window['earnings'], sumOfParts: array_sum($window['sources'])),
            ],
            totalLabel: $totalLabel ?? translate('Earnings'),
            total: $window['earnings'],
        );
    }

    protected function expensesBreakdown(array $window, string $caption, ?string $totalLabel = null): array
    {
        return $this->guideBreakdown(
            title: translate('How expenses are made up'),
            caption: $caption,
            lines: [
                ...$this->keyedLines(values: $window['types'], labels: $this->expenseTypeLabels()),
                $this->guideRemainder(label: translate('Other expenses'), total: $window['expenses'], sumOfParts: array_sum($window['types'])),
            ],
            totalLabel: $totalLabel ?? translate('Expenses'),
            total: $window['expenses'],
        );
    }

    protected function profitBreakdown(array $window, string $caption, ?string $totalLabel = null): array
    {
        return $this->guideBreakdown(
            title: translate('How profit is worked out'),
            caption: $caption,
            lines: [
                $this->guideLine(label: translate('Earnings'), value: $window['earnings'], operator: ''),
                $this->guideLine(label: translate('Expenses'), value: $window['expenses'], operator: self::GUIDE_MINUS),
            ],
            totalLabel: $totalLabel ?? translate('Profit or loss'),
            total: $window['earnings'] - $window['expenses'],
        );
    }

    protected function moneyGrowthTitle(float $current, float $previous): ?string
    {
        return $this->growthPercent(current: $current, previous: $previous) === null ? ($current > 0 ? '+' : '').$this->fullMoney(usdAmount: $current) : null;
    }

    protected function keyedLines(array $values, array $labels, bool $isMoney = true, bool $isNegative = false): array
    {
        $lines = [];

        foreach ($values as $key => $value) {
            $lines[] = $this->guideLine(
                label: $labels[$key] ?? translate('Other'),
                value: (float) $value,
                operator: $isNegative ? self::GUIDE_MINUS : self::GUIDE_PLUS,
                isMoney: $isMoney,
                isOptional: true,
            );
        }

        return $lines;
    }

    private function ledgerWindow(CarbonInterface $from, CarbonInterface $to, ?string $module, ?array $ownerScope): array
    {
        $totals = $ownerScope === null
            ? $this->ledgerDailySummaryService->getAccountTotals(from: $from, to: $to, businessModule: $module)
            : $this->ledgerReportService->getAccountTotals(from: $from, to: $to, businessModule: $module, ownerScope: $ownerScope);
        $sources = [];
        $types = [];

        foreach ($totals['revenue'] as $code => $amount) {
            $key = self::EARNING_SOURCES[$code] ?? 'commission';
            $sources[$key] = ($sources[$key] ?? 0) + $amount;
        }

        foreach ($totals['expenses'] as $code => $amount) {
            $key = self::EXPENSE_TYPES[$code] ?? 'adjustment';
            $types[$key] = ($types[$key] ?? 0) + $amount;
        }

        return ['earnings' => array_sum($totals['revenue']), 'expenses' => array_sum($totals['expenses']), 'sources' => $sources, 'types' => $types];
    }

    private function legacyWindow(CarbonInterface $from, CarbonInterface $to, bool $includesRetail, ?array $wholesale): array
    {
        $window = ['earnings' => 0.0, 'expenses' => 0.0, 'sources' => [], 'types' => []];

        if ($includesRetail) {
            $earnings = $this->earningReportService->getAdminEarningReport(dateType: self::LEGACY_DATE_TYPE, from: $from->format('Y-m-d'), to: $to->format('Y-m-d'))['summary'] ?? [];
            $expenses = $this->expenseTransactionReportService->getExpenseSummary(dateType: self::LEGACY_DATE_TYPE, from: $from->format('Y-m-d'), to: $to->format('Y-m-d'));
            $window['sources'] = [
                'inhouse' => (float) ($earnings['total_in_house_earning'] ?? 0) - (float) ($earnings['total_refund_given'] ?? 0) + (float) ($earnings['total_refund_tax'] ?? 0),
                'commission' => (float) ($earnings['total_commission'] ?? 0),
                'delivery' => (float) ($earnings['total_shipping_earning'] ?? 0),
            ];
            $window['types'] = [
                'marketing' => (float) ($expenses['total_expense'] ?? 0),
                'delivery' => (float) ($earnings['total_deliveryman_incentive'] ?? 0),
            ];
            $window['earnings'] = array_sum($window['sources']);
            $window['expenses'] = array_sum($window['types']);
        }

        if ($wholesale !== null) {
            $window['earnings'] += $wholesale['earnings'];
            $window['expenses'] += $wholesale['expenses'];
            $window['sources']['wholesale'] = $wholesale['earnings'];
            $window['types']['wholesale'] = $wholesale['expenses'];
        }

        return $window;
    }
}

<?php

namespace App\Services\New\Ledger;

use Alimrun\Ledger\Facades\Ledger;
use Alimrun\Ledger\Models\Entry;
use Alimrun\Ledger\Models\Journal;
use Alimrun\Ledger\Support\Amount;
use App\Enums\BusinessModule;
use App\Enums\LedgerAccount;
use App\Enums\LedgerEvent;
use App\Enums\LedgerTag;
use App\Events\LedgerJournalsBackfilledEvent;
use App\Services\BaseService;
use App\Services\New\VendorCommissionDuePaymentService;
use App\Utils\RequestMemo;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LedgerPostingService extends BaseService
{
    public const ORIGIN_LIVE = 'live';

    public const ORIGIN_BACKFILL = 'backfill';

    public const ORIGIN_OPENING = 'opening';

    public const SOURCE_DELIVERY_MAN_EARNING_SETTLEMENT = 'dm_earning_settlement';

    public const RESULT_POSTED = 'posted';

    public const RESULT_ALREADY_POSTED = 'already_posted';

    public const RESULT_AMOUNT_MISMATCH = 'amount_mismatch';

    public const RESULT_NOTHING_TO_POST = 'nothing_to_post';

    public const RESULT_NOT_POSTED = 'not_posted';

    public const RESULT_LEDGER_DISABLED = 'ledger_disabled';

    public const RESULT_REFUSED = 'refused';

    public const OWNER_ADMIN = 'admin';

    public const OWNER_VENDOR = 'seller';

    public const BEARER_PLATFORM = ['inhouse', 'admin'];

    public const BEARER_SELLER = 'seller';

    public const SHIPPING_INHOUSE = 'inhouse_shipping';

    public const SHIPPING_SELLERWISE = 'sellerwise_shipping';

    public const PAID_FROM_GATEWAY = 'gateway';

    public const PAID_FROM_WALLET = 'wallet';

    public const PAYOUT_PENDING = 0;

    public const PAYOUT_APPROVED = 1;

    public const PAYOUT_DENIED = 2;

    public const WALLET_ADD_FUND = 'add_fund';

    public const WALLET_ADD_FUND_BY_ADMIN = 'add_fund_by_admin';

    public const WALLET_LOYALTY_POINT = 'loyalty_point';

    public const LOYALTY_ORDER_PLACE = 'order_place';

    public const LOYALTY_REFUND_ORDER = 'refund_order';

    private const POINT_VALUE_SCALE = 6;

    private const SEPARATE_CONNECTION_LOG_MEMO_KEY = 'ledger:separate-connection-logged';

    private const COLLECTOR_LINE_NO = 1;

    private const ALIGNMENT_SIDES = [
        'collected_cash' => 'debit',
        'cash_in_hand' => 'debit',
        'total_earning' => 'credit',
        'pending_withdraw' => 'credit',
        'current_balance' => 'credit',
        'wallet_balance' => 'credit',
    ];

    public const WALLET_DUE_PAYMENT_FOR_ORDER = 'due_payment_for_order';

    public const WALLET_RETURN_ORDER_AMOUNT = ['return_order_amount_by_admin', 'return_order_amount_by_seller'];

    public const PAYMENT_METHOD_OFFLINE = 'offline_payment';

    public const AUCTION_OWNER_ADMIN = 'admin';

    public const PAYMENT_METHOD_CASH = 'cash';

    public const PAYMENT_METHOD_CASH_ON_DELIVERY = 'cash_on_delivery';

    public const WALLET_AUCTION_ENTRY_FEE = 'auction_entry_fee';

    private const SOURCE_AUCTION_TRANSACTION = 'auction_transaction';

    private const SOURCE_AUCTION_WALLET_TRANSACTION = 'auction_wallet_transaction';

    public const WALLET_AUCTION_CLAIM_PAYMENT = 'auction_claim_payment';

    public const WALLET_AUCTION_COMMISSION_PAYMENT = 'auction_commission_payment';

    public const WALLET_AUCTION_REFUND = 'auction_refund';

    public const WALLET_POSTED_ELSEWHERE = ['order_place', 'order_refund', self::WALLET_AUCTION_REFUND];

    public const REFERENCE_EARNED_BY_REFERRAL = 'earned_by_referral';

    private const MISMATCH_TOLERANCE = '0.000001';

    private const REFUNDED_DISCOUNT_TAGS = [
        'coupon' => [LedgerTag::COUPON, LedgerTag::FREE_DELIVERY_COUPON],
        'referral' => [LedgerTag::REFERRAL],
    ];

    private const PLATFORM_DISCOUNT_ACCOUNTS = [LedgerAccount::PLATFORM_COUPON_DISCOUNTS, LedgerAccount::FREE_DELIVERY_SUBSIDY, LedgerAccount::REFERRAL_DISCOUNT];

    private static bool $isReplayingBackfill = false;

    public function __construct(Journal $journal)
    {
        parent::__construct($journal);
    }

    public function replayBackfillBatch(Closure $replay): void
    {
        $lastJournalId = (int) $this->query()->max('id');
        self::$isReplayingBackfill = true;

        try {
            Ledger::transaction($replay);
        } finally {
            self::$isReplayingBackfill = false;
        }

        $journalIds = $this->query()->where('id', '>', $lastJournalId)->where('origin', self::ORIGIN_BACKFILL)->orderBy('id')->pluck('id')->all();

        if ($journalIds !== []) {
            event(new LedgerJournalsBackfilledEvent(journalIds: $journalIds));
        }
    }

    public function isReplayingBackfill(): bool
    {
        return self::$isReplayingBackfill;
    }

    public function getJournalDays(array $journalIds): array
    {
        return $this->query()->toBase()->whereIn('id', $journalIds)->distinct()->selectRaw('DATE(occurred_at) AS occurred_day')->pluck('occurred_day')->all();
    }

    public function getCustomerWalletEntryIds(array $journalIds): array
    {
        return Entry::query()
            ->whereIn('journal_id', $journalIds)
            ->where('party_type', LedgerAccount::PARTY_CUSTOMER)
            ->where('account_id', Ledger::account(LedgerAccount::CUSTOMER_WALLET)->getKey())
            ->orderBy('id')
            ->pluck('id')
            ->all();
    }

    public function orderDeliveredKey(int|string $orderId): string
    {
        return 'order:'.$orderId.':delivered';
    }

    public function deliverymanEarningKey(int|string $orderId): string
    {
        return 'order:'.$orderId.':dm_earning';
    }

    public function walletTransactionKey(string $transactionId): string
    {
        return 'wallet:'.$transactionId;
    }

    public function isPosted(string $key): bool
    {
        return Ledger::find($key) !== null;
    }

    public function isPostedForUpdate(string $key): bool
    {
        return $this->query()->where('idempotency_key', $key)->lockForUpdate()->exists();
    }

    public function buildOrderDeliveredLines(array $order): array
    {
        $goodsLines = $order['goods_lines'];
        $goods = array_reduce($goodsLines, fn (BigDecimal $sum, array $line): BigDecimal => $sum->plus(Amount::of($line['amount'])), Amount::zero());
        $coupon = Amount::of($order['coupon_amount'] ?? 0);
        $tax = Amount::of($order['tax'] ?? 0);
        $shipping = Amount::of($order['shipping_cost'] ?? 0);
        $freeDelivery = ($order['is_shipping_free'] ?? false) ? Amount::of($order['extra_discount'] ?? 0) : Amount::zero();
        $referral = Amount::of($order['referral_discount'] ?? 0);
        $commission = Amount::of($order['commission'] ?? 0);
        $ownerDiscount = Amount::of($order['owner_discount'] ?? 0);
        $customerAmount = $goods->minus($coupon)->minus($ownerDiscount)->plus($tax)->plus($shipping)->minus($freeDelivery)->minus($referral);
        $isVendorOrder = $order['seller_is'] === self::OWNER_VENDOR;
        $seller = [LedgerAccount::PARTY_SELLER, $order['seller_id']];
        $couponBornByPlatform = ! $isVendorOrder || in_array($order['coupon_bearer'], self::BEARER_PLATFORM, true);
        $isFreeDeliveryCoupon = (bool) ($order['coupon_is_free_delivery'] ?? false);
        $couponAccount = $isFreeDeliveryCoupon ? LedgerAccount::FREE_DELIVERY_SUBSIDY : LedgerAccount::PLATFORM_COUPON_DISCOUNTS;
        $couponTag = $isFreeDeliveryCoupon ? LedgerTag::FREE_DELIVERY_COUPON : LedgerTag::COUPON;
        $referralBornBySeller = $isVendorOrder && ($order['referral_bearer'] ?? null) === self::BEARER_SELLER;
        $freeDeliveryBornByPlatform = ! $isVendorOrder || $order['free_delivery_bearer'] !== self::BEARER_SELLER;

        $lines = [$this->line('debit', $order['collector_account'], $customerAmount, $order['collector_party'], LedgerTag::ORDER_AMOUNT)];

        foreach ($goodsLines as $goodsLine) {
            $lines[] = $this->line('credit', $isVendorOrder ? LedgerAccount::PAYABLE_TO_VENDORS : LedgerAccount::INHOUSE_SALES, $goodsLine['amount'], $isVendorOrder ? $seller : null, LedgerTag::GOODS, $goodsLine['reference'] ?? null);
        }

        $lines[] = $couponBornByPlatform
            ? $this->line('debit', $couponAccount, $coupon, null, $couponTag)
            : $this->line('debit', LedgerAccount::PAYABLE_TO_VENDORS, $coupon, $seller, $couponTag);

        $lines[] = $isVendorOrder
            ? $this->line('debit', LedgerAccount::PAYABLE_TO_VENDORS, $ownerDiscount, $seller, LedgerTag::OWNER_DISCOUNT)
            : $this->line('debit', LedgerAccount::PLATFORM_COUPON_DISCOUNTS, $ownerDiscount, null, LedgerTag::OWNER_DISCOUNT);

        if ($isVendorOrder) {
            $lines[] = $this->line('debit', LedgerAccount::PAYABLE_TO_VENDORS, $commission, $seller, LedgerTag::COMMISSION);
            $lines[] = $this->line('credit', LedgerAccount::COMMISSION_REVENUE, $commission, null, LedgerTag::COMMISSION);
        }

        $lines[] = $isVendorOrder
            ? $this->line('credit', LedgerAccount::PAYABLE_TO_VENDORS, $tax, $seller, LedgerTag::TAX)
            : $this->line('credit', LedgerAccount::TAX_PAYABLE, $tax, null, LedgerTag::TAX);

        $lines[] = $isVendorOrder && $order['shipping_responsibility'] === self::SHIPPING_SELLERWISE
            ? $this->line('credit', LedgerAccount::PAYABLE_TO_VENDORS, $shipping, $seller, LedgerTag::SHIPPING)
            : $this->line('credit', LedgerAccount::SHIPPING_REVENUE, $shipping, null, LedgerTag::SHIPPING);

        $lines[] = $freeDeliveryBornByPlatform
            ? $this->line('debit', LedgerAccount::FREE_DELIVERY_SUBSIDY, $freeDelivery, null, LedgerTag::FREE_DELIVERY)
            : $this->line('debit', LedgerAccount::PAYABLE_TO_VENDORS, $freeDelivery, $seller, LedgerTag::FREE_DELIVERY);

        $lines[] = $referralBornBySeller
            ? $this->line('debit', LedgerAccount::PAYABLE_TO_VENDORS, $referral, $seller, LedgerTag::REFERRAL)
            : $this->line('debit', LedgerAccount::REFERRAL_DISCOUNT, $referral, null, LedgerTag::REFERRAL);

        return [
            'customer_amount' => (string) $customerAmount,
            'lines' => array_values(array_filter($lines, fn (array $line): bool => Amount::of($line['amount'])->isPositive())),
        ];
    }

    public function postOrderDelivered(array $order, string $origin = self::ORIGIN_LIVE): string
    {
        $built = $this->buildOrderDeliveredLines(order: $order);

        if (Amount::of($built['customer_amount'])->minus(Amount::of($order['order_amount']))->abs()->isGreaterThan(Amount::of(self::MISMATCH_TOLERANCE))) {
            return self::RESULT_AMOUNT_MISMATCH;
        }

        return $this->postJournal(
            event: LedgerEvent::ORDER_DELIVERED,
            key: $this->orderDeliveredKey(orderId: $order['id']),
            lines: $built['lines'],
            context: $this->orderContext(order: $order, occurredAt: $order['delivered_at'], origin: $origin),
        );
    }

    public function orderDeliveryCorrectionKey(int|string $orderId): string
    {
        return 'order:'.$orderId.':delivery_corrected';
    }

    public function buildOrderDeliveredCorrectionLines(array $order): array
    {
        $deliveredJournal = $this->activeOrderDeliveredJournal(orderId: $order['id']);

        if ($deliveredJournal === null
            || Ledger::find($this->orderDeliveryCorrectionKey(orderId: $order['id'])) !== null
            || Ledger::find('order:'.$order['id'].':returned') !== null) {
            return [];
        }

        $built = $this->buildOrderDeliveredLines(order: $order);

        if (Amount::of($built['customer_amount'])->minus(Amount::of($order['order_amount']))->abs()->isGreaterThan(Amount::of(self::MISMATCH_TOLERANCE))) {
            return [];
        }

        $differences = [];

        foreach ($built['lines'] as $line) {
            $signedAmount = $line['side'] === 'debit' ? Amount::of($line['amount']) : Amount::of($line['amount'])->negated();
            $differences = $this->addEntryDifference(differences: $differences, line: $line, signedAmount: $signedAmount);
        }

        foreach ($this->journalEntryLines(journal: $deliveredJournal) as $line) {
            $signedAmount = $line['side'] === 'debit' ? Amount::of($line['amount'])->negated() : Amount::of($line['amount']);
            $differences = $this->addEntryDifference(differences: $differences, line: $line, signedAmount: $signedAmount);
        }

        $lines = array_values(array_filter(array_map(
            fn (array $difference): array => $this->line($difference['net']->isNegative() ? 'credit' : 'debit', $difference['line']['account'], $difference['net']->abs(), $difference['line']['party'], $difference['line']['tag'], $difference['line']['reference']),
            $differences,
        ), fn (array $line): bool => Amount::of($line['amount'])->isGreaterThan(Amount::of(self::MISMATCH_TOLERANCE))));
        usort($lines, fn (array $first, array $second): int => ($second['tag'] === LedgerTag::ORDER_AMOUNT) <=> ($first['tag'] === LedgerTag::ORDER_AMOUNT));

        return $lines;
    }

    public function postOrderDeliveredCorrection(array $order, string $origin = self::ORIGIN_BACKFILL): string
    {
        $lines = $this->buildOrderDeliveredCorrectionLines(order: $order);

        if ($lines === []) {
            return self::RESULT_NOTHING_TO_POST;
        }

        $deliveredJournal = $this->activeOrderDeliveredJournal(orderId: $order['id']);

        return $this->postJournal(
            event: LedgerEvent::ORDER_DELIVERY_CORRECTED,
            key: $this->orderDeliveryCorrectionKey(orderId: $order['id']),
            lines: $lines,
            context: $this->orderContext(order: $order, occurredAt: (string) $deliveredJournal->occurred_at, origin: $origin) + ['meta' => ['corrects' => $deliveredJournal->idempotency_key]],
        );
    }

    public function getOrderDeliveryRedateDate(array $order): ?string
    {
        $deliveredKey = $this->orderDeliveredKey(orderId: $order['id']);
        $deliveredJournal = Ledger::find($deliveredKey);

        if ($deliveredJournal === null
            || $deliveredJournal->reversal()->exists()
            || Ledger::find('order:'.$order['id'].':returned') !== null
            || $deliveredJournal->occurred_at->equalTo(Carbon::parse($order['delivered_at']))) {
            return null;
        }

        return $order['delivered_at'];
    }

    public function redateOrderDelivery(array $order): string
    {
        $occurredAt = $this->getOrderDeliveryRedateDate(order: $order);

        if ($occurredAt === null) {
            return self::RESULT_NOTHING_TO_POST;
        }

        return DB::transaction(function () use ($order, $occurredAt): string {
            $result = $this->redateJournal(key: $this->orderDeliveredKey(orderId: $order['id']), occurredAt: $occurredAt);

            if ($result === self::RESULT_POSTED && Ledger::find($this->orderDeliveryCorrectionKey(orderId: $order['id'])) !== null) {
                $this->redateJournal(key: $this->orderDeliveryCorrectionKey(orderId: $order['id']), occurredAt: $occurredAt);
            }

            return $result;
        });
    }

    private function activeOrderDeliveredJournal(int|string $orderId): ?Journal
    {
        return $this->activeJournal(key: $this->orderDeliveredKey(orderId: $orderId));
    }

    private function activeOrderDeliveryCorrectionJournal(int|string $orderId): ?Journal
    {
        return $this->activeJournal(key: $this->orderDeliveryCorrectionKey(orderId: $orderId));
    }

    private function activeJournal(string $key): ?Journal
    {
        $journal = Ledger::find($key);

        if ($journal === null || ! $journal->reversal()->exists()) {
            return $journal;
        }

        return Ledger::find($key.':redated');
    }

    private function journalEntryLines(Journal $journal): array
    {
        return $journal->entries()->with('account')->orderBy('line_no')->get()
            ->map(fn ($entry): array => $this->line(
                Amount::of($entry->debit)->isPositive() ? 'debit' : 'credit',
                $entry->account->code,
                Amount::of($entry->debit)->isPositive() ? (string) $entry->debit : (string) $entry->credit,
                $entry->party_type === null ? null : [$entry->party_type, (string) $entry->party_id],
                $entry->tag,
                $entry->reference_type === null ? null : [$entry->reference_type, (string) $entry->reference_id],
            ))
            ->all();
    }

    private function addEntryDifference(array $differences, array $line, BigDecimal $signedAmount): array
    {
        $key = implode('|', [
            $line['account'],
            $line['party'][0] ?? '',
            (string) ($line['party'][1] ?? ''),
            $line['tag'],
            $line['reference'][0] ?? '',
            (string) ($line['reference'][1] ?? ''),
        ]);
        $differences[$key] ??= ['line' => $line, 'net' => Amount::zero()];
        $differences[$key]['net'] = $differences[$key]['net']->plus($signedAmount);

        return $differences;
    }

    public function postOrderPaid(array $order, string $paidFrom, string $origin = self::ORIGIN_LIVE): string
    {
        $source = $paidFrom === self::PAID_FROM_WALLET
            ? $this->line('debit', LedgerAccount::CUSTOMER_WALLET, $order['order_amount'], $order['customer_party'], LedgerTag::WALLET)
            : $this->line('debit', LedgerAccount::PAYMENT_GATEWAY_CLEARING, $order['order_amount'], null, LedgerTag::ORDER_AMOUNT);

        return $this->postJournal(
            event: LedgerEvent::ORDER_PAID,
            key: 'payment:order:'.$order['id'],
            lines: [$source, $this->line('credit', LedgerAccount::CUSTOMER_ORDER_PREPAYMENTS, $order['order_amount'], $order['customer_party'], LedgerTag::ORDER_AMOUNT)],
            context: $this->orderContext(order: $order, occurredAt: $order['placed_at'], origin: $origin),
        );
    }

    public function postOrderCancelledPaid(array $order, string $origin = self::ORIGIN_LIVE): string
    {
        $paidJournal = Ledger::find('payment:order:'.$order['id']);

        if ($paidJournal === null || Ledger::find('order:'.$order['id'].':delivered') !== null) {
            return self::RESULT_NOTHING_TO_POST;
        }

        return $this->postJournal(
            event: LedgerEvent::ORDER_CANCELLED_PAID,
            key: 'order:'.$order['id'].':cancelled_paid',
            lines: $this->buildOrderCancelledPaidLines(amount: $paidJournal->totalDebit(), customerParty: $order['customer_party']),
            context: $this->orderContext(order: $order, occurredAt: $order['status_changed_at'], origin: $origin),
        );
    }

    public function postOrderReturned(array $order, string $origin = self::ORIGIN_LIVE): string
    {
        return $this->postDeliveredOrderReversal(order: $order, event: LedgerEvent::ORDER_RETURNED, origin: $origin);
    }

    public function postOrderCancelledAfterDelivery(array $order, string $origin = self::ORIGIN_LIVE): string
    {
        return $this->postDeliveredOrderReversal(order: $order, event: LedgerEvent::ORDER_CANCELLED_AFTER_DELIVERY, origin: $origin);
    }

    private function postDeliveredOrderReversal(array $order, string $event, string $origin): string
    {
        $deliveredJournal = $this->activeOrderDeliveredJournal(orderId: $order['id']);

        if ($deliveredJournal === null) {
            return self::RESULT_NOTHING_TO_POST;
        }

        $entries = $this->deliveredOrderEntries(deliveredJournal: $deliveredJournal, correctionJournal: $this->activeOrderDeliveryCorrectionJournal(orderId: $order['id']));

        return $this->postJournal(
            event: $event,
            key: 'order:'.$order['id'].':returned',
            lines: $this->buildOrderReturnedLines(deliveredEntries: $entries, customerParty: $order['customer_party']),
            context: $this->orderContext(order: $order, occurredAt: $order['status_changed_at'], origin: $origin),
        );
    }

    private function deliveredOrderEntries(Journal $deliveredJournal, ?Journal $correctionJournal): array
    {
        $differences = [];

        foreach ([$deliveredJournal, $correctionJournal] as $journal) {
            foreach ($journal === null ? [] : $this->journalEntryLines(journal: $journal) as $line) {
                $signedAmount = $line['side'] === 'debit' ? Amount::of($line['amount']) : Amount::of($line['amount'])->negated();
                $differences = $this->addEntryDifference(differences: $differences, line: $line, signedAmount: $signedAmount);
            }
        }

        $entries = [];
        $lineNo = self::COLLECTOR_LINE_NO;

        foreach ($differences as $difference) {
            $isCollectorLine = $difference['line']['tag'] === LedgerTag::ORDER_AMOUNT;
            $entries[] = [
                'line_no' => $isCollectorLine ? self::COLLECTOR_LINE_NO : ++$lineNo,
                'account' => $difference['line']['account'],
                'debit' => (string) ($difference['net']->isPositive() ? $difference['net'] : Amount::zero()),
                'credit' => (string) ($difference['net']->isNegative() ? $difference['net']->abs() : Amount::zero()),
                'party' => $difference['line']['party'],
                'tag' => $difference['line']['tag'],
                'reference' => $difference['line']['reference'],
            ];
        }

        return $entries;
    }

    public function buildOrderReturnedLines(array $deliveredEntries, array $customerParty): array
    {
        $lines = [];

        foreach ($deliveredEntries as $entry) {
            $isCollectorLine = $entry['line_no'] === self::COLLECTOR_LINE_NO;
            $debit = Amount::of($entry['debit']);
            $credit = Amount::of($entry['credit']);

            if ($isCollectorLine) {
                $lines[] = $this->line('credit', LedgerAccount::REFUNDS_PAYABLE, $debit->minus($credit), $customerParty, LedgerTag::REFUND);

                continue;
            }

            $lines[] = $debit->isPositive()
                ? $this->line('credit', $entry['account'], $debit, $entry['party'], $entry['tag'], $entry['reference'])
                : $this->line('debit', $entry['account'], $credit, $entry['party'], $entry['tag'], $entry['reference']);
        }

        return $lines;
    }

    public function buildOrderCancelledPaidLines(BigDecimal|int|float|string $amount, array $customerParty): array
    {
        return [
            $this->line('debit', LedgerAccount::CUSTOMER_ORDER_PREPAYMENTS, $amount, $customerParty, LedgerTag::ORDER_AMOUNT),
            $this->line('credit', LedgerAccount::REFUNDS_PAYABLE, $amount, $customerParty, LedgerTag::REFUND),
        ];
    }

    public function postDeliverymanEarning(array $order, int $deliveryManId, string $origin = self::ORIGIN_LIVE): string
    {
        $amount = $order['deliveryman_charge'] ?? 0;
        $cost = $this->line('debit', LedgerAccount::DELIVERY_MAN_CHARGES, $amount, null, LedgerTag::INCENTIVE);

        return $this->postJournal(
            event: LedgerEvent::ORDER_DELIVERY_MAN_EARNING,
            key: $this->deliverymanEarningKey(orderId: $order['id']),
            lines: [$cost, $this->line('credit', LedgerAccount::PAYABLE_TO_DELIVERY_MEN, $amount, [LedgerAccount::PARTY_DELIVERY_MAN, $deliveryManId], LedgerTag::INCENTIVE)],
            context: $this->orderContext(order: $order, occurredAt: $order['delivered_at'], origin: $origin),
        );
    }

    public function buildRefundLines(array $refund): array
    {
        $isVendorOrder = $refund['seller_is'] === self::OWNER_VENDOR;
        $refundTax = $isVendorOrder ? Amount::of(0) : $this->refundTaxShare(amount: $refund['amount'], tax: $refund['tax'] ?? 0);
        $commissionShare = Amount::of($isVendorOrder ? ($refund['admin_commission_share'] ?? 0) : 0);
        $discountReversals = $isVendorOrder ? $this->buildVendorCouponReversalLines(refund: $refund) : $this->buildRefundDiscountReversalLines(refund: $refund);
        $borneBy = $isVendorOrder
            ? [
                $this->line('debit', LedgerAccount::PAYABLE_TO_VENDORS, Amount::of($refund['amount'])->minus($commissionShare)->plus($this->sumLineAmounts(lines: $discountReversals)), [LedgerAccount::PARTY_SELLER, $refund['seller_id']], LedgerTag::REFUND),
                $this->line('debit', LedgerAccount::COMMISSION_REVENUE, $commissionShare, null, LedgerTag::COMMISSION),
            ]
            : [
                $this->line('debit', LedgerAccount::INHOUSE_SALES, Amount::of($refund['amount'])->minus($refundTax)->plus($this->sumLineAmounts(lines: $discountReversals)), null, LedgerTag::REFUND),
                $this->line('debit', LedgerAccount::TAX_PAYABLE, $refundTax, null, LedgerTag::TAX),
            ];
        $owedTo = $refund['to_wallet']
            ? $this->line('credit', LedgerAccount::CUSTOMER_WALLET, $refund['amount'], $refund['customer_party'], LedgerTag::REFUND)
            : $this->line('credit', LedgerAccount::REFUNDS_PAYABLE, $refund['amount'], $refund['customer_party'], LedgerTag::REFUND);

        return [...$borneBy, $owedTo, ...$discountReversals];
    }

    public function buildRefundDiscountCorrectionLines(array $refund): array
    {
        if ($refund['seller_is'] === self::OWNER_VENDOR) {
            return [];
        }

        $accrual = $this->activeRefundAccrual(refundId: (int) $refund['id']);

        if ($accrual === null || $this->hasRefundDiscountReversal(journal: $accrual) || Ledger::find($this->refundDiscountCorrectionKey(refundId: $refund['id'])) !== null) {
            return [];
        }

        $reversals = $this->buildRefundDiscountReversalLines(refund: [...$refund, 'discount_bearers' => $this->getDeliveredDiscountBearers(orderId: $refund['order_id'])]);

        if ($reversals === []) {
            return [];
        }

        return [$this->line('debit', LedgerAccount::INHOUSE_SALES, $this->sumLineAmounts(lines: $reversals), null, LedgerTag::REFUND), ...$reversals];
    }

    public function postRefundDiscountCorrection(array $refund, string $origin = self::ORIGIN_BACKFILL): string
    {
        $lines = $this->buildRefundDiscountCorrectionLines(refund: $refund);

        if ($lines === []) {
            return self::RESULT_NOTHING_TO_POST;
        }

        return $this->postJournal(
            event: LedgerEvent::REFUND_DISCOUNT_CORRECTED,
            key: $this->refundDiscountCorrectionKey(refundId: $refund['id']),
            lines: $lines,
            context: $this->refundContext(refund: $refund, origin: $origin) + ['meta' => ['corrects' => $this->activeRefundAccrual(refundId: (int) $refund['id'])?->idempotency_key]],
        );
    }

    public function refundDiscountCorrectionKey(int|string $refundId): string
    {
        return 'refund:'.$refundId.':discount_corrected';
    }

    private function buildVendorCouponReversalLines(array $refund): array
    {
        $couponShare = Amount::of($refund['platform_coupon_share'] ?? 0);

        if (! $couponShare->isPositive()) {
            return [];
        }

        $bearer = $refund['discount_bearers']['coupon'] ?? ['account' => LedgerAccount::PLATFORM_COUPON_DISCOUNTS, 'tag' => LedgerTag::COUPON];

        return [$this->line('credit', $bearer['account'], $couponShare, null, $bearer['tag'])];
    }

    private function buildRefundDiscountReversalLines(array $refund): array
    {
        $refundedRatio = $this->refundedLineRatio(refund: $refund);
        $lines = [];

        foreach ($refund['discount_bearers'] ?? [] as $discount => $bearer) {
            $share = Amount::of($refund[$discount.'_share'] ?? 0)->multipliedBy($refundedRatio)->toScale(Amount::SCALE, RoundingMode::HALF_UP);
            $lines[] = $this->line('credit', $bearer['account'], $share, null, $bearer['tag']);
        }

        return array_values(array_filter($lines, fn (array $line): bool => Amount::of($line['amount'])->isPositive()));
    }

    private function refundedLineRatio(array $refund): BigDecimal
    {
        $refundable = Amount::of($refund['refundable_amount'] ?? 0);
        $amount = Amount::of($refund['amount']);

        if (! $refundable->isPositive() || $amount->isGreaterThanOrEqualTo($refundable)) {
            return BigDecimal::one();
        }

        return $amount->dividedBy($refundable, Amount::SCALE, RoundingMode::HALF_UP);
    }

    public function getDeliveredDiscountBearers(int|string $orderId): array
    {
        $deliveredJournal = Ledger::find($this->orderDeliveredKey(orderId: $orderId));

        if ($deliveredJournal === null) {
            return [];
        }

        $discountEntries = $deliveredJournal->entries()->with('account')
            ->where('debit', '>', 0)
            ->whereIn('tag', array_merge(...array_values(self::REFUNDED_DISCOUNT_TAGS)))
            ->orderBy('line_no')
            ->get()
            ->filter(fn ($entry): bool => in_array($entry->account->code, self::PLATFORM_DISCOUNT_ACCOUNTS, true));
        $bearers = [];

        foreach (self::REFUNDED_DISCOUNT_TAGS as $discount => $tags) {
            $entry = $discountEntries->first(fn ($entry): bool => in_array($entry->tag, $tags, true));

            if ($entry !== null) {
                $bearers[$discount] = ['account' => $entry->account->code, 'tag' => $entry->tag];
            }
        }

        return $bearers;
    }

    private function hasRefundDiscountReversal(Journal $journal): bool
    {
        return $journal->entries()
            ->where('credit', '>', 0)
            ->whereIn('tag', array_merge(...array_values(self::REFUNDED_DISCOUNT_TAGS)))
            ->exists();
    }

    private function sumLineAmounts(array $lines): BigDecimal
    {
        return array_reduce($lines, fn (BigDecimal $sum, array $line): BigDecimal => $sum->plus(Amount::of($line['amount'])), Amount::zero());
    }

    public function postRefund(array $refund, string $origin = self::ORIGIN_LIVE): array
    {
        $context = $this->refundContext(refund: $refund, origin: $origin);
        $results = [];
        $accrual = $this->activeRefundAccrual(refundId: (int) $refund['id']);
        $isOrderReturned = Ledger::find('order:'.$refund['order_id'].':returned') !== null;

        if ($accrual === null && ! $isOrderReturned) {
            $results[] = $this->postRefundAccrual(refund: $refund, origin: $origin);
            $accrual = $this->activeRefundAccrual(refundId: (int) $refund['id']);
        }

        $walletAlreadyCredited = $accrual !== null && $accrual->entries()->where('credit', '>', 0)->whereHas('account', fn ($account) => $account->where('code', LedgerAccount::CUSTOMER_WALLET))->exists();

        if ($refund['to_wallet'] && ! $walletAlreadyCredited) {
            $results[] = $this->postJournal(
                event: LedgerEvent::REFUND_PAID_TO_WALLET,
                key: 'refund:'.$refund['id'].':to_wallet',
                lines: [
                    $this->line('debit', LedgerAccount::REFUNDS_PAYABLE, $refund['amount'], $refund['customer_party'], LedgerTag::REFUND),
                    $this->line('credit', LedgerAccount::CUSTOMER_WALLET, $refund['amount'], $refund['customer_party'], LedgerTag::REFUND),
                ],
                context: $context,
            );
        }

        if (! $refund['to_wallet'] && $refund['paid_out']) {
            $results[] = $this->postJournal(
                event: LedgerEvent::REFUND_PAID_OUT,
                key: 'refund:'.$refund['id'].':paid_out',
                lines: [
                    $this->line('debit', LedgerAccount::REFUNDS_PAYABLE, $refund['amount'], $refund['customer_party'], LedgerTag::REFUND),
                    $this->line('credit', LedgerAccount::BANK, $refund['amount'], null, LedgerTag::REFUND),
                ],
                context: $context,
            );
        }

        return $results;
    }

    public function postRefundAccrual(array $refund, string $origin = self::ORIGIN_LIVE): string
    {
        if ($this->activeRefundAccrual(refundId: (int) $refund['id']) !== null) {
            return self::RESULT_ALREADY_POSTED;
        }

        if (Ledger::find('order:'.$refund['order_id'].':returned') !== null) {
            return self::RESULT_NOTHING_TO_POST;
        }

        $previousAccruals = $this->query()->where('source_type', 'refund')->where('source_id', (string) $refund['id'])->where('event', LedgerEvent::REFUND_APPROVED)->count();

        return $this->postJournal(
            event: LedgerEvent::REFUND_APPROVED,
            key: 'refund:'.$refund['id'].':approved'.($previousAccruals > 0 ? ':'.($previousAccruals + 1) : ''),
            lines: $this->buildRefundLines(refund: [...$refund, 'to_wallet' => false, 'discount_bearers' => $this->getDeliveredDiscountBearers(orderId: $refund['order_id'])]),
            context: $this->refundContext(refund: $refund, origin: $origin),
        );
    }

    public function reverseRefundAccrual(int $refundId): string
    {
        $accrual = $this->activeRefundAccrual(refundId: $refundId);

        if ($accrual === null || Ledger::find('refund:'.$refundId.':to_wallet') !== null || Ledger::find('refund:'.$refundId.':paid_out') !== null) {
            return self::RESULT_NOTHING_TO_POST;
        }

        $result = $this->reverseJournal(journal: $accrual, reason: 'refund approval withdrawn');
        $correction = Ledger::find($this->refundDiscountCorrectionKey(refundId: $refundId));

        if ($result === self::RESULT_POSTED && $correction !== null && ! $correction->reversal()->exists()) {
            $this->reverseJournal(journal: $correction, reason: 'refund approval withdrawn');
        }

        return $result;
    }

    private function activeRefundAccrual(int $refundId): ?Journal
    {
        return $this->query()
            ->where('source_type', 'refund')
            ->where('source_id', (string) $refundId)
            ->where('event', LedgerEvent::REFUND_APPROVED)
            ->whereNull('reversal_of_id')
            ->whereDoesntHave('reversal')
            ->latest('id')
            ->first();
    }

    private function refundContext(array $refund, string $origin): array
    {
        return ['source' => ['refund', $refund['id']], 'segment' => $refund['business_module'], 'occurred_at' => $refund['refunded_at'], 'origin' => $origin, 'payment_method' => $refund['payment_method']];
    }

    public function postPayout(array $payout, string $origin = self::ORIGIN_LIVE): array
    {
        $isSeller = $payout['party_type'] === LedgerAccount::PARTY_SELLER;
        $party = [$payout['party_type'], $payout['party_id']];
        $payable = $isSeller ? LedgerAccount::PAYABLE_TO_VENDORS : LedgerAccount::PAYABLE_TO_DELIVERY_MEN;
        $inProcess = $isSeller ? LedgerAccount::VENDOR_PAYOUTS_IN_PROCESS : LedgerAccount::DELIVERY_MAN_PAYOUTS_IN_PROCESS;
        $keyPrefix = 'payout:'.$payout['party_type'].':'.$payout['id'];
        $context = ['source' => ['withdraw_request', $payout['id']], 'segment' => null, 'origin' => $origin, 'payment_method' => null];

        $results = [$this->postJournal(
            event: LedgerEvent::PAYOUT_REQUESTED,
            key: $this->payoutRequestKey(withdrawRequestId: (int) $payout['id'], keyPrefix: $keyPrefix, amount: $payout['amount']),
            lines: [$this->line('debit', $payable, $payout['amount'], $party, LedgerTag::PAYOUT), $this->line('credit', $inProcess, $payout['amount'], $party, LedgerTag::PAYOUT)],
            context: $context + ['occurred_at' => $payout['requested_at']],
        )];

        if ($payout['status'] === self::PAYOUT_APPROVED) {
            $results[] = $this->postJournal(
                event: LedgerEvent::PAYOUT_APPROVED,
                key: $keyPrefix.':approved',
                lines: [$this->line('debit', $inProcess, $payout['amount'], $party, LedgerTag::PAYOUT), $this->line('credit', LedgerAccount::BANK, $payout['amount'], null, LedgerTag::PAYOUT)],
                context: $context + ['occurred_at' => $payout['decided_at']],
            );
        }

        if ($payout['status'] === self::PAYOUT_DENIED) {
            $results[] = $this->postJournal(
                event: LedgerEvent::PAYOUT_DENIED,
                key: $keyPrefix.':denied',
                lines: [$this->line('debit', $inProcess, $payout['amount'], $party, LedgerTag::PAYOUT), $this->line('credit', $payable, $payout['amount'], $party, LedgerTag::PAYOUT)],
                context: $context + ['occurred_at' => $payout['decided_at']],
            );
        }

        return $results;
    }

    public function reversePayoutRequest(int $withdrawRequestId, string $reason): string
    {
        $request = $this->activePayoutRequest(withdrawRequestId: $withdrawRequestId);

        if ($request === null || $this->isPayoutDecided(withdrawRequestId: $withdrawRequestId)) {
            return self::RESULT_NOTHING_TO_POST;
        }

        return $this->reverseJournal(journal: $request, reason: $reason);
    }

    private function payoutRequestKey(int $withdrawRequestId, string $keyPrefix, BigDecimal|int|float|string $amount): string
    {
        $activeRequest = $this->activePayoutRequest(withdrawRequestId: $withdrawRequestId);

        if ($activeRequest !== null && ($this->isPayoutDecided(withdrawRequestId: $withdrawRequestId) || Amount::of((string) $activeRequest->entries()->sum('debit'))->isEqualTo(Amount::of($amount)))) {
            return (string) $activeRequest->idempotency_key;
        }

        $this->reversePayoutRequest(withdrawRequestId: $withdrawRequestId, reason: 'withdraw amount changed');

        $previousRequests = $this->payoutRequestJournals(withdrawRequestId: $withdrawRequestId)->whereNull('reversal_of_id')->count();

        return $previousRequests === 0 ? $keyPrefix.':requested' : $keyPrefix.':requested:'.($previousRequests + 1);
    }

    private function activePayoutRequest(int $withdrawRequestId): ?Journal
    {
        return $this->payoutRequestJournals(withdrawRequestId: $withdrawRequestId)
            ->whereNull('reversal_of_id')
            ->whereDoesntHave('reversal')
            ->latest('id')
            ->first();
    }

    private function isPayoutDecided(int $withdrawRequestId): bool
    {
        return $this->query()
            ->where('source_type', 'withdraw_request')
            ->where('source_id', (string) $withdrawRequestId)
            ->whereIn('event', [LedgerEvent::PAYOUT_APPROVED, LedgerEvent::PAYOUT_DENIED])
            ->exists();
    }

    private function payoutRequestJournals(int $withdrawRequestId): Builder
    {
        return $this->query()
            ->where('source_type', 'withdraw_request')
            ->where('source_id', (string) $withdrawRequestId)
            ->where('event', LedgerEvent::PAYOUT_REQUESTED);
    }

    public function postCashCollected(array $collection, string $origin = self::ORIGIN_LIVE): string
    {
        $receiver = $collection['collected_by'] === self::OWNER_VENDOR
            ? $this->line('debit', LedgerAccount::CASH_HELD_BY_VENDORS, $collection['amount'], [LedgerAccount::PARTY_SELLER, $collection['collector_id']], LedgerTag::CASH)
            : $this->line('debit', LedgerAccount::CASH_ON_HAND, $collection['amount'], null, LedgerTag::CASH);

        return $this->postJournal(
            event: LedgerEvent::CASH_COLLECTED,
            key: 'cash:'.$collection['id'],
            lines: [$receiver, $this->line('credit', LedgerAccount::CASH_HELD_BY_DELIVERY_MEN, $collection['amount'], [LedgerAccount::PARTY_DELIVERY_MAN, $collection['delivery_man_id']], LedgerTag::CASH)],
            context: ['source' => ['delivery_man_transaction', $collection['id']], 'segment' => null, 'occurred_at' => $collection['collected_at'], 'origin' => $origin, 'payment_method' => null, 'transaction_ref' => $collection['transaction_id'] ?? null, 'meta' => $this->cashCollectionMeta(collection: $collection)],
        );
    }

    public function postDeliverymanEarningSettlement(array $settlement, string $origin = self::ORIGIN_LIVE): string
    {
        $party = [LedgerAccount::PARTY_DELIVERY_MAN, $settlement['delivery_man_id']];

        return $this->postJournal(
            event: LedgerEvent::DELIVERY_MAN_EARNING_SETTLED,
            key: 'dm_earning_settlement:'.$settlement['id'],
            lines: [
                $this->line('debit', LedgerAccount::PAYABLE_TO_DELIVERY_MEN, $settlement['amount'], $party, LedgerTag::CASH),
                $this->line('credit', LedgerAccount::CASH_HELD_BY_DELIVERY_MEN, $settlement['amount'], $party, LedgerTag::CASH),
            ],
            context: ['source' => [self::SOURCE_DELIVERY_MAN_EARNING_SETTLEMENT, $settlement['id']], 'segment' => null, 'occurred_at' => $settlement['settled_at'], 'origin' => $origin, 'payment_method' => null, 'transaction_ref' => $settlement['id'], 'meta' => ['settled_by' => $settlement['settled_by'], 'settler_id' => (string) $settlement['settler_id']]],
        );
    }

    public function postCourierFeeCharged(array $shipment, string $origin = self::ORIGIN_LIVE): string
    {
        return $this->postJournal(
            event: LedgerEvent::COURIER_FEE_CHARGED,
            key: 'courier_fee:'.$shipment['consignment_id'],
            lines: [
                $this->line('debit', LedgerAccount::COURIER_FEES, $shipment['delivery_fee'], null, LedgerTag::COURIER_FEE),
                $this->line('credit', LedgerAccount::CASH_HELD_BY_COURIERS, $shipment['delivery_fee'], null, LedgerTag::COURIER_FEE),
            ],
            context: ['source' => ['order', $shipment['order_id']], 'segment' => $shipment['business_module'] ?? null, 'occurred_at' => $shipment['charged_at'], 'origin' => $origin, 'payment_method' => null, 'transaction_ref' => $shipment['consignment_id']],
        );
    }

    public function postCourierCodRemitted(array $remittance, string $origin = self::ORIGIN_LIVE): string
    {
        return $this->postJournal(
            event: LedgerEvent::COURIER_COD_REMITTED,
            key: 'courier_cod:'.$remittance['consignment_id'],
            lines: [
                $this->line('debit', LedgerAccount::BANK, $remittance['amount'], null, LedgerTag::CASH),
                $this->line('credit', LedgerAccount::CASH_HELD_BY_COURIERS, $remittance['amount'], null, LedgerTag::CASH),
            ],
            context: ['source' => ['order', $remittance['order_id']], 'segment' => $remittance['business_module'] ?? null, 'occurred_at' => $remittance['remitted_at'], 'origin' => $origin, 'payment_method' => null, 'transaction_ref' => $remittance['consignment_id']],
        );
    }

    public function postVendorCashCollected(array $collection, string $origin = self::ORIGIN_LIVE): string
    {
        return $this->postJournal(
            event: LedgerEvent::CASH_COLLECTED_FROM_VENDOR,
            key: 'vendor_cash:'.$collection['id'],
            lines: [
                $this->line('debit', LedgerAccount::CASH_ON_HAND, $collection['amount'], null, LedgerTag::CASH),
                $this->line('credit', LedgerAccount::CASH_HELD_BY_VENDORS, $collection['amount'], [LedgerAccount::PARTY_SELLER, $collection['seller_id']], LedgerTag::CASH),
            ],
            context: ['source' => ['vendor_cash_collection', $collection['id']], 'segment' => null, 'occurred_at' => $collection['collected_at'], 'origin' => $origin, 'payment_method' => null],
        );
    }

    public function postVendorCommissionDuePaid(array $payment, string $origin = self::ORIGIN_LIVE): string
    {
        $seller = [LedgerAccount::PARTY_SELLER, $payment['seller_id']];
        $sourceAccount = match ($payment['payment_method']) {
            VendorCommissionDuePaymentService::METHOD_WALLET => LedgerAccount::PAYABLE_TO_VENDORS,
            VendorCommissionDuePaymentService::METHOD_OFFLINE => LedgerAccount::BANK,
            default => LedgerAccount::PAYMENT_GATEWAY_CLEARING,
        };
        $sourceParty = $sourceAccount === LedgerAccount::PAYABLE_TO_VENDORS ? $seller : null;

        return $this->postJournal(
            event: LedgerEvent::VENDOR_COMMISSION_DUE_PAID,
            key: 'vendor_commission_due:'.$payment['id'],
            lines: [
                $this->line('debit', $sourceAccount, $payment['order_amount'], $sourceParty, LedgerTag::COMMISSION),
                $this->line('credit', LedgerAccount::CASH_HELD_BY_VENDORS, $payment['order_amount'], $seller, LedgerTag::COMMISSION),
                $this->line('debit', $sourceAccount, $payment['credited_amount'], $sourceParty, LedgerTag::COMMISSION),
                $this->line('credit', LedgerAccount::PAYABLE_TO_VENDORS, $payment['credited_amount'], $seller, LedgerTag::COMMISSION),
            ],
            context: ['source' => ['vendor_commission_due_payment', $payment['id']], 'segment' => null, 'occurred_at' => $payment['paid_at'], 'origin' => $origin, 'payment_method' => $payment['payment_method'], 'transaction_ref' => $payment['transaction_ref'] ?? null],
        );
    }

    public function postAuctionCommissionFromVendorWallet(array $payment, string $origin = self::ORIGIN_LIVE): string
    {
        return $this->postJournal(
            event: LedgerEvent::AUCTION_COMMISSION_PAID,
            key: 'auction_commission:'.$payment['id'],
            lines: $this->buildAuctionCommissionFromVendorWalletLines(amount: $payment['amount'], sellerId: $payment['seller_id']),
            context: ['source' => ['auction_commission_payment', $payment['id']], 'segment' => BusinessModule::AUCTION, 'occurred_at' => $payment['paid_at'], 'origin' => $origin, 'payment_method' => self::PAID_FROM_WALLET],
        );
    }

    public function postOrderEditDueCollected(array $edit, string $origin = self::ORIGIN_LIVE): string
    {
        $customer = [LedgerAccount::PARTY_CUSTOMER, $edit['customer_id']];

        return $this->postJournal(
            event: LedgerEvent::ORDER_EDIT_DUE_COLLECTED,
            key: 'order_edit:'.$edit['id'].':due_collected',
            lines: [
                $this->line('debit', LedgerAccount::PAYMENT_GATEWAY_CLEARING, $edit['amount'], null, LedgerTag::ORDER_AMOUNT),
                $this->line('credit', LedgerAccount::CUSTOMER_ORDER_PREPAYMENTS, $edit['amount'], $customer, LedgerTag::ORDER_AMOUNT),
            ],
            context: ['source' => ['order', $edit['order_id']], 'segment' => $edit['business_module'] ?? null, 'occurred_at' => $edit['paid_at'], 'origin' => $origin, 'payment_method' => $edit['payment_method'] ?? null],
        );
    }

    public function postOrderEditAmountRefunded(array $edit, string $origin = self::ORIGIN_LIVE): string
    {
        $customer = [LedgerAccount::PARTY_CUSTOMER, $edit['customer_id']];
        $paidFrom = ($edit['payment_method'] ?? null) === self::PAYMENT_METHOD_CASH ? LedgerAccount::CASH_ON_HAND : LedgerAccount::BANK;

        return $this->postJournal(
            event: LedgerEvent::ORDER_EDIT_AMOUNT_REFUNDED,
            key: 'order_edit:'.$edit['id'].':amount_refunded',
            lines: [
                $this->line('debit', LedgerAccount::CUSTOMER_ORDER_PREPAYMENTS, $edit['amount'], $customer, LedgerTag::ORDER_AMOUNT),
                $this->line('credit', $paidFrom, $edit['amount'], null, LedgerTag::ORDER_AMOUNT),
            ],
            context: ['source' => ['order', $edit['order_id']], 'segment' => $edit['business_module'] ?? null, 'occurred_at' => $edit['returned_at'], 'origin' => $origin, 'payment_method' => $edit['payment_method'] ?? null],
        );
    }

    public function postAuctionEntryFeeCollected(array $fee, string $origin = self::ORIGIN_LIVE): string
    {
        $receivedInto = $fee['payment_method'] === self::PAYMENT_METHOD_OFFLINE ? LedgerAccount::BANK : LedgerAccount::PAYMENT_GATEWAY_CLEARING;

        return $this->postJournal(
            event: LedgerEvent::AUCTION_ENTRY_FEE,
            key: 'auction_entry_fee:'.$fee['id'],
            lines: [
                $this->line('debit', $receivedInto, $fee['amount'], null, LedgerTag::ENTRY_FEE),
                $this->line('credit', LedgerAccount::AUCTION_ENTRY_FEE_REVENUE, $fee['amount'], null, LedgerTag::ENTRY_FEE),
            ],
            context: ['source' => [self::SOURCE_AUCTION_TRANSACTION, $fee['id']], 'segment' => BusinessModule::AUCTION, 'occurred_at' => $fee['paid_at'], 'origin' => $origin, 'payment_method' => $fee['payment_method']],
        );
    }

    public function postAuctionPaymentRefundDue(array $payment, string $origin = self::ORIGIN_LIVE): string
    {
        return $this->postJournal(
            event: LedgerEvent::AUCTION_PAYMENT_REFUND_DUE,
            key: $this->auctionPaymentRefundDueKey(transactionId: $payment['id']),
            lines: [
                $this->line('debit', LedgerAccount::PAYMENT_GATEWAY_CLEARING, $payment['amount'], null, LedgerTag::REFUND),
                $this->line('credit', LedgerAccount::REFUNDS_PAYABLE, $payment['amount'], $this->auctionRefundParty(payment: $payment), LedgerTag::REFUND),
            ],
            context: ['source' => [self::SOURCE_AUCTION_TRANSACTION, $payment['id']], 'segment' => BusinessModule::AUCTION, 'occurred_at' => $payment['received_at'], 'origin' => $origin, 'payment_method' => $payment['payment_method'], 'transaction_ref' => $payment['transaction_ref'] ?? null],
        );
    }

    public function postAuctionPaymentRefunded(array $payment, string $origin = self::ORIGIN_LIVE): string
    {
        return $this->postJournal(
            event: LedgerEvent::AUCTION_PAYMENT_REFUNDED,
            key: $this->auctionPaymentRefundDueKey(transactionId: $payment['id']).':refunded',
            lines: [
                $this->line('debit', LedgerAccount::REFUNDS_PAYABLE, $payment['amount'], $this->auctionRefundParty(payment: $payment), LedgerTag::REFUND),
                $this->line('credit', LedgerAccount::BANK, $payment['amount'], null, LedgerTag::REFUND),
            ],
            context: ['source' => [self::SOURCE_AUCTION_TRANSACTION, $payment['id']], 'segment' => BusinessModule::AUCTION, 'occurred_at' => $payment['refunded_at'], 'origin' => $origin, 'payment_method' => $payment['payment_method'], 'transaction_ref' => $payment['refund_reference'] ?? null],
        );
    }

    public function postAuctionPaymentRefundedToWallet(array $payment, string $origin = self::ORIGIN_LIVE): string
    {
        $party = $this->auctionRefundParty(payment: $payment);
        $isSellerWallet = $party[0] === LedgerAccount::PARTY_SELLER;

        return $this->postJournal(
            event: LedgerEvent::AUCTION_PAYMENT_REFUNDED_TO_WALLET,
            key: $this->auctionPaymentRefundDueKey(transactionId: $payment['id']).':to_wallet',
            lines: [
                $this->line('debit', LedgerAccount::REFUNDS_PAYABLE, $payment['amount'], $party, LedgerTag::REFUND),
                $this->line('credit', $isSellerWallet ? LedgerAccount::PAYABLE_TO_VENDORS : LedgerAccount::CUSTOMER_WALLET, $payment['amount'], $party, LedgerTag::REFUND),
            ],
            context: [
                'source' => [self::SOURCE_AUCTION_TRANSACTION, $payment['id']],
                'segment' => BusinessModule::AUCTION,
                'occurred_at' => $payment['refunded_at'],
                'origin' => $origin,
                'payment_method' => $payment['payment_method'],
                'transaction_ref' => $payment['refund_reference'] ?? null,
                'meta' => $isSellerWallet ? [] : array_filter([
                    'wallet_transaction_id' => $payment['refund_reference'] ?? null,
                    'wallet_type' => self::WALLET_AUCTION_REFUND,
                    'reference' => self::WALLET_AUCTION_REFUND,
                ], fn (?string $value): bool => filled($value)),
            ],
        );
    }

    public function auctionPaymentRefundDueKey(int|string $transactionId): string
    {
        return 'auction_refund_due:'.$transactionId;
    }

    public function postAuctionCommissionCollectedByGateway(array $payment, string $origin = self::ORIGIN_LIVE): string
    {
        return $this->postJournal(
            event: LedgerEvent::AUCTION_COMMISSION_PAID,
            key: 'auction_commission:'.$payment['id'],
            lines: [
                $this->line('debit', LedgerAccount::PAYMENT_GATEWAY_CLEARING, $payment['amount'], null, LedgerTag::COMMISSION),
                $this->line('credit', LedgerAccount::AUCTION_COMMISSION_REVENUE, $payment['amount'], null, LedgerTag::COMMISSION),
            ],
            context: ['source' => ['auction_commission_payment', $payment['id']], 'segment' => BusinessModule::AUCTION, 'occurred_at' => $payment['paid_at'], 'origin' => $origin, 'payment_method' => $payment['payment_method'] ?? null, 'transaction_ref' => $payment['transaction_ref'] ?? null, 'meta' => ['payer_type' => $payment['party_type'], 'payer_id' => (string) $payment['party_id']]],
        );
    }

    public function postAuctionCommissionCollectedOffline(array $payment, string $origin = self::ORIGIN_LIVE): string
    {
        return $this->postJournal(
            event: LedgerEvent::AUCTION_COMMISSION_PAID,
            key: 'auction_commission:'.$payment['id'],
            lines: [
                $this->line('debit', LedgerAccount::BANK, $payment['amount'], null, LedgerTag::COMMISSION),
                $this->line('credit', LedgerAccount::AUCTION_COMMISSION_REVENUE, $payment['amount'], null, LedgerTag::COMMISSION),
            ],
            context: ['source' => ['auction_commission_payment', $payment['id']], 'segment' => BusinessModule::AUCTION, 'occurred_at' => $payment['paid_at'], 'origin' => $origin, 'payment_method' => self::PAYMENT_METHOD_OFFLINE],
        );
    }

    public function postAuctionCommissionWithheldFromPayout(array $payment, string $origin = self::ORIGIN_LIVE): string
    {
        return $this->postJournal(
            event: LedgerEvent::AUCTION_COMMISSION_PAID,
            key: 'auction_commission:'.$payment['id'],
            lines: [
                $this->line('debit', LedgerAccount::PAYABLE_TO_AUCTION_OWNERS, $payment['amount'], $this->auctionOwnerParty(ownerType: $payment['owner_type'], ownerId: $payment['owner_id']), LedgerTag::COMMISSION),
                $this->line('credit', LedgerAccount::AUCTION_COMMISSION_REVENUE, $payment['amount'], null, LedgerTag::COMMISSION),
            ],
            context: ['source' => ['auction_commission_payment', $payment['id']], 'segment' => BusinessModule::AUCTION, 'occurred_at' => $payment['paid_at'], 'origin' => $origin, 'payment_method' => $payment['payment_method']],
        );
    }

    public function postAuctionClaimCollected(array $claim, string $origin = self::ORIGIN_LIVE): string
    {
        if ($this->activeAuctionClaim(transactionId: $claim['id']) !== null) {
            return self::RESULT_ALREADY_POSTED;
        }

        $receivedInto = match ($claim['payment_method']) {
            self::PAYMENT_METHOD_OFFLINE => LedgerAccount::BANK,
            self::PAYMENT_METHOD_CASH_ON_DELIVERY => LedgerAccount::CASH_ON_HAND,
            default => LedgerAccount::PAYMENT_GATEWAY_CLEARING,
        };

        return $this->postJournal(
            event: LedgerEvent::AUCTION_CLAIM_PAID,
            key: $this->nextAuctionClaimKey(transactionId: $claim['id']),
            lines: [
                $this->line('debit', $receivedInto, $claim['amount'], null, LedgerTag::ORDER_AMOUNT),
                $this->auctionClaimCreditLine(ownerType: $claim['owner_type'], ownerId: $claim['owner_id'], amount: $claim['amount'], tag: LedgerTag::ORDER_AMOUNT),
            ],
            context: ['source' => [self::SOURCE_AUCTION_TRANSACTION, $claim['id']], 'segment' => BusinessModule::AUCTION, 'occurred_at' => $claim['paid_at'], 'origin' => $origin, 'payment_method' => $claim['payment_method'], 'transaction_ref' => $claim['transaction_ref'] ?? null, 'meta' => ['payer_type' => LedgerAccount::PARTY_CUSTOMER, 'payer_id' => (string) $claim['customer_id']]],
        );
    }

    public function auctionClaimKey(int|string $transactionId): string
    {
        return 'auction_claim:'.$transactionId;
    }

    public function reverseAuctionClaimCollected(int|string $transactionId): string
    {
        $claim = $this->activeAuctionClaim(transactionId: $transactionId);

        if ($claim === null) {
            return self::RESULT_NOTHING_TO_POST;
        }

        return $this->reverseJournal(journal: $claim, reason: 'auction claim payment withdrawn');
    }

    private function nextAuctionClaimKey(int|string $transactionId): string
    {
        $previousClaims = $this->auctionClaimJournals(transactionId: $transactionId)->whereNull('reversal_of_id')->count();

        return $previousClaims === 0
            ? $this->auctionClaimKey(transactionId: $transactionId)
            : $this->auctionClaimKey(transactionId: $transactionId).':'.($previousClaims + 1);
    }

    private function activeAuctionClaim(int|string $transactionId): ?Journal
    {
        return $this->auctionClaimJournals(transactionId: $transactionId)
            ->whereNull('reversal_of_id')
            ->whereDoesntHave('reversal')
            ->latest('id')
            ->first();
    }

    private function auctionClaimJournals(int|string $transactionId): Builder
    {
        return $this->query()
            ->where('source_type', self::SOURCE_AUCTION_TRANSACTION)
            ->where('source_id', (string) $transactionId)
            ->where('event', LedgerEvent::AUCTION_CLAIM_PAID);
    }

    public function postAuctionPayout(array $payout, string $origin = self::ORIGIN_LIVE): string
    {
        return $this->postJournal(
            event: LedgerEvent::AUCTION_PAYOUT,
            key: $this->auctionPayoutKey(transactionId: $payout['id']),
            lines: [
                $this->line('debit', LedgerAccount::PAYABLE_TO_AUCTION_OWNERS, $payout['amount'], $this->auctionOwnerParty(ownerType: $payout['owner_type'], ownerId: $payout['owner_id']), LedgerTag::PAYOUT),
                $this->line('credit', LedgerAccount::BANK, $payout['amount'], null, LedgerTag::PAYOUT),
            ],
            context: ['source' => [self::SOURCE_AUCTION_TRANSACTION, $payout['id']], 'segment' => BusinessModule::AUCTION, 'occurred_at' => $payout['paid_at'], 'origin' => $origin, 'payment_method' => $payout['payment_method'] ?? null],
        );
    }

    public function postAuctionBalanceToVendorWallet(array $movement, string $origin = self::ORIGIN_LIVE): string
    {
        $seller = [LedgerAccount::PARTY_SELLER, $movement['seller_id']];

        return $this->postJournal(
            event: LedgerEvent::AUCTION_BALANCE_TO_VENDOR_WALLET,
            key: 'auction_wallet_move:'.$movement['id'],
            lines: [
                $this->line('debit', LedgerAccount::PAYABLE_TO_AUCTION_OWNERS, $movement['amount'], $seller, LedgerTag::PAYOUT),
                $this->line('credit', LedgerAccount::PAYABLE_TO_VENDORS, $movement['amount'], $seller, LedgerTag::PAYOUT),
            ],
            context: ['source' => [self::SOURCE_AUCTION_WALLET_TRANSACTION, $movement['id']], 'segment' => BusinessModule::AUCTION, 'occurred_at' => $movement['moved_at'], 'origin' => $origin, 'payment_method' => null, 'transaction_ref' => $movement['reference'] ?? null],
        );
    }

    public function postAuctionCommissionOverpaid(array $payment, string $origin = self::ORIGIN_LIVE): string
    {
        return $this->postJournal(
            event: LedgerEvent::AUCTION_COMMISSION_OVERPAID,
            key: 'auction_commission_overpaid:'.$payment['id'],
            lines: [
                $this->line('debit', LedgerAccount::PAYMENT_GATEWAY_CLEARING, $payment['amount'], null, LedgerTag::COMMISSION),
                $this->line('credit', LedgerAccount::PAYABLE_TO_AUCTION_OWNERS, $payment['amount'], $this->auctionOwnerParty(ownerType: $payment['owner_type'], ownerId: $payment['owner_id']), LedgerTag::COMMISSION),
            ],
            context: ['source' => [self::SOURCE_AUCTION_WALLET_TRANSACTION, $payment['id']], 'segment' => BusinessModule::AUCTION, 'occurred_at' => $payment['paid_at'], 'origin' => $origin, 'payment_method' => null, 'transaction_ref' => $payment['reference'] ?? null],
        );
    }

    public function auctionPayoutKey(int|string $transactionId): string
    {
        return 'auction_payout:'.$transactionId;
    }

    public function buildAuctionCommissionFromVendorWalletLines(BigDecimal|int|float|string $amount, int|string $sellerId): array
    {
        return [
            $this->line('debit', LedgerAccount::PAYABLE_TO_VENDORS, $amount, [LedgerAccount::PARTY_SELLER, $sellerId], LedgerTag::COMMISSION),
            $this->line('credit', LedgerAccount::AUCTION_COMMISSION_REVENUE, $amount, null, LedgerTag::COMMISSION),
        ];
    }

    public function cashCollectionMeta(array $collection): array
    {
        return array_filter([
            'transaction_id' => $collection['transaction_id'] ?? null,
            'collected_by' => $collection['collected_by'],
            'collector_id' => isset($collection['collector_id']) ? (string) $collection['collector_id'] : null,
        ], fn (mixed $value): bool => $value !== null && $value !== '');
    }

    public function postWalletTransaction(array $walletRow, string $origin = self::ORIGIN_LIVE): string
    {
        $mapping = $this->walletMapping(walletRow: $walletRow, unconvertedLoyaltyValue: $this->unconvertedLoyaltyValue(walletRow: $walletRow));

        if ($mapping === null) {
            return self::RESULT_NOTHING_TO_POST;
        }

        return $this->postJournal(
            event: $mapping['event'],
            key: $this->walletTransactionKey(transactionId: (string) $walletRow['transaction_id']),
            lines: $mapping['lines'],
            context: ['source' => ['wallet_transaction', $walletRow['id'] ?? $walletRow['transaction_id']], 'segment' => $this->walletSegment(walletRow: $walletRow), 'occurred_at' => $walletRow['created_at'], 'origin' => $origin, 'payment_method' => $walletRow['payment_method'] ?? null, 'transaction_ref' => $walletRow['transaction_id'] ?? null, 'meta' => $this->walletMeta(walletRow: $walletRow)],
        );
    }

    private function unconvertedLoyaltyValue(array $walletRow): BigDecimal
    {
        if (($walletRow['transaction_type'] ?? null) !== self::WALLET_LOYALTY_POINT) {
            return Amount::zero();
        }

        return $this->getPartyBalance(accountCode: LedgerAccount::LOYALTY_POINTS_NOT_CONVERTED, party: [LedgerAccount::PARTY_CUSTOMER, $walletRow['user_id']]);
    }

    public function postLoyaltyPointTransaction(array $pointRow, string $origin = self::ORIGIN_LIVE): string
    {
        $built = $this->buildLoyaltyPointLines(pointRow: $pointRow);

        if ($built === null) {
            return self::RESULT_NOTHING_TO_POST;
        }

        return $this->postJournal(
            event: $built['event'],
            key: 'loyalty:'.$pointRow['id'],
            lines: $built['lines'],
            context: ['source' => ['loyalty_point_transaction', $pointRow['id']], 'segment' => $pointRow['business_module'] ?? null, 'occurred_at' => $pointRow['created_at'], 'origin' => $origin, 'payment_method' => null, 'transaction_ref' => $pointRow['transaction_id'] ?? null],
        );
    }

    public function buildLoyaltyPointLines(array $pointRow): ?array
    {
        $rate = Amount::of($pointRow['exchange_rate'] ?? 0);

        if (! $rate->isPositive()) {
            return null;
        }

        $customer = [LedgerAccount::PARTY_CUSTOMER, $pointRow['user_id']];
        $earned = Amount::of($pointRow['credit'] ?? 0)->dividedBy($rate, self::POINT_VALUE_SCALE, RoundingMode::HALF_UP);
        $takenBack = Amount::of($pointRow['debit'] ?? 0)->dividedBy($rate, self::POINT_VALUE_SCALE, RoundingMode::HALF_UP);

        return match ($pointRow['transaction_type']) {
            self::LOYALTY_ORDER_PLACE => ['event' => LedgerEvent::LOYALTY_EARNED, 'lines' => [
                $this->line('debit', LedgerAccount::LOYALTY_POINTS_NOT_CONVERTED, $earned, $customer, LedgerTag::LOYALTY),
                $this->line('credit', LedgerAccount::LOYALTY_POINTS_OWED, $earned, $customer, LedgerTag::LOYALTY),
            ]],
            self::LOYALTY_REFUND_ORDER => ['event' => LedgerEvent::LOYALTY_REVERSED, 'lines' => [
                $this->line('debit', LedgerAccount::LOYALTY_POINTS_OWED, $takenBack, $customer, LedgerTag::LOYALTY),
                $this->line('credit', LedgerAccount::LOYALTY_POINTS_NOT_CONVERTED, $takenBack, $customer, LedgerTag::LOYALTY),
            ]],
            default => null,
        };
    }

    public function postLoyaltyConversionCorrection(string $conversionKey, string $origin = self::ORIGIN_BACKFILL): string
    {
        $conversion = Ledger::find($conversionKey);

        if ($conversion === null || $conversion->event !== LedgerEvent::LOYALTY_CONVERTED) {
            return self::RESULT_NOTHING_TO_POST;
        }

        $customerLine = $conversion->entries()->whereHas('account', fn ($account) => $account->where('code', LedgerAccount::CUSTOMER_WALLET))->first();
        $expenseBooked = $conversion->entries()->whereHas('account', fn ($account) => $account->where('code', LedgerAccount::LOYALTY_POINT_CONVERSIONS))->exists();

        if ($customerLine === null || ! $expenseBooked) {
            return self::RESULT_NOTHING_TO_POST;
        }

        $amount = Amount::of($customerLine->credit);
        $customer = [$customerLine->party_type, $customerLine->party_id];

        return $this->postJournal(
            event: LedgerEvent::LOYALTY_CONVERSION_CORRECTED,
            key: $conversionKey.':loyalty_corrected',
            lines: [
                $this->line('debit', LedgerAccount::LOYALTY_POINTS_OWED, $amount, $customer, LedgerTag::LOYALTY),
                $this->line('credit', LedgerAccount::LOYALTY_POINT_CONVERSIONS, $amount, null, LedgerTag::LOYALTY),
            ],
            context: ['source' => [$conversion->source_type, $conversion->source_id], 'segment' => $conversion->segment, 'occurred_at' => (string) $conversion->occurred_at, 'origin' => $origin, 'payment_method' => null],
        );
    }

    public function walletMeta(array $walletRow): array
    {
        return array_filter([
            'wallet_transaction_id' => $walletRow['transaction_id'] ?? null,
            'wallet_type' => $walletRow['transaction_type'] ?? null,
            'reference' => $walletRow['reference'] ?? null,
            'admin_bonus' => (float) ($walletRow['admin_bonus'] ?? 0) > 0 ? (string) $walletRow['admin_bonus'] : null,
        ], fn (mixed $value): bool => $value !== null && $value !== '');
    }

    public function walletSegment(array $walletRow): string
    {
        if (! empty($walletRow['business_module'])) {
            return $walletRow['business_module'];
        }

        return in_array($walletRow['transaction_type'] ?? null, [self::WALLET_AUCTION_ENTRY_FEE, self::WALLET_AUCTION_CLAIM_PAYMENT, self::WALLET_AUCTION_COMMISSION_PAYMENT, self::WALLET_AUCTION_REFUND], true)
            ? BusinessModule::AUCTION
            : BusinessModule::RETAIL;
    }

    private function auctionClaimCreditLine(?string $ownerType, int|string|null $ownerId, BigDecimal|int|float|string $amount, string $tag): array
    {
        if ($ownerType === self::AUCTION_OWNER_ADMIN) {
            return $this->line('credit', LedgerAccount::INHOUSE_SALES, $amount, null, $tag);
        }

        return $this->line('credit', LedgerAccount::PAYABLE_TO_AUCTION_OWNERS, $amount, $this->auctionOwnerParty(ownerType: $ownerType, ownerId: $ownerId), $tag);
    }

    private function auctionOwnerParty(?string $ownerType, int|string|null $ownerId): ?array
    {
        return in_array($ownerType, [LedgerAccount::PARTY_SELLER, LedgerAccount::PARTY_CUSTOMER], true) ? [$ownerType, $ownerId] : null;
    }

    private function walletMapping(array $walletRow, ?BigDecimal $unconvertedLoyaltyValue = null): ?array
    {
        $customer = [LedgerAccount::PARTY_CUSTOMER, $walletRow['user_id']];
        $credit = Amount::of($walletRow['credit'] ?? 0);
        $debit = Amount::of($walletRow['debit'] ?? 0);
        $bonus = Amount::of($walletRow['admin_bonus'] ?? 0);
        $type = $walletRow['transaction_type'];
        $unconvertedLoyaltyValue ??= Amount::zero();

        if (in_array($type, self::WALLET_POSTED_ELSEWHERE, true)) {
            return null;
        }

        if ($type === self::WALLET_ADD_FUND) {
            return ['event' => LedgerEvent::WALLET_TOPUP, 'lines' => [
                $this->line('debit', LedgerAccount::PAYMENT_GATEWAY_CLEARING, $credit, null, LedgerTag::WALLET),
                $this->line('debit', LedgerAccount::WALLET_TOPUP_BONUS, $bonus, null, LedgerTag::BONUS),
                $this->line('credit', LedgerAccount::CUSTOMER_WALLET, $credit->plus($bonus), $customer, LedgerTag::WALLET),
            ]];
        }

        if ($type === self::WALLET_ADD_FUND_BY_ADMIN) {
            $isReferral = ($walletRow['reference'] ?? null) === self::REFERENCE_EARNED_BY_REFERRAL;

            return ['event' => $isReferral ? LedgerEvent::REFERRAL_EARNED : LedgerEvent::WALLET_ADMIN_CREDIT, 'lines' => [
                $this->line('debit', $isReferral ? LedgerAccount::REFERRAL_EARNINGS : LedgerAccount::WALLET_ADJUSTMENTS, $credit, null, LedgerTag::WALLET),
                $this->line('credit', LedgerAccount::CUSTOMER_WALLET, $credit, $customer, LedgerTag::WALLET),
            ]];
        }

        if ($type === self::WALLET_LOYALTY_POINT) {
            $expensed = BigDecimal::min($credit, BigDecimal::max($unconvertedLoyaltyValue, Amount::zero()));

            return ['event' => LedgerEvent::LOYALTY_CONVERTED, 'lines' => [
                $this->line('debit', LedgerAccount::LOYALTY_POINTS_OWED, $credit, $customer, LedgerTag::LOYALTY),
                $this->line('credit', LedgerAccount::CUSTOMER_WALLET, $credit, $customer, LedgerTag::LOYALTY),
                $this->line('debit', LedgerAccount::LOYALTY_POINT_CONVERSIONS, $expensed, null, LedgerTag::LOYALTY),
                $this->line('credit', LedgerAccount::LOYALTY_POINTS_NOT_CONVERTED, $expensed, $customer, LedgerTag::LOYALTY),
            ]];
        }

        if ($type === self::WALLET_DUE_PAYMENT_FOR_ORDER) {
            return ['event' => LedgerEvent::WALLET_ORDER_DUE_PAID, 'lines' => [
                $this->line('debit', LedgerAccount::CUSTOMER_WALLET, $debit, $customer, LedgerTag::WALLET),
                $this->line('credit', LedgerAccount::CUSTOMER_ORDER_PREPAYMENTS, $debit, $customer, LedgerTag::WALLET),
            ]];
        }

        if (in_array($type, self::WALLET_RETURN_ORDER_AMOUNT, true)) {
            return ['event' => LedgerEvent::WALLET_ORDER_AMOUNT_RETURNED, 'lines' => [
                $this->line('debit', LedgerAccount::CUSTOMER_ORDER_PREPAYMENTS, $credit, $customer, LedgerTag::WALLET),
                $this->line('credit', LedgerAccount::CUSTOMER_WALLET, $credit, $customer, LedgerTag::WALLET),
            ]];
        }

        if ($type === self::WALLET_AUCTION_ENTRY_FEE) {
            return ['event' => LedgerEvent::AUCTION_ENTRY_FEE, 'lines' => [
                $this->line('debit', LedgerAccount::CUSTOMER_WALLET, $debit, $customer, LedgerTag::ENTRY_FEE),
                $this->line('credit', LedgerAccount::AUCTION_ENTRY_FEE_REVENUE, $debit, null, LedgerTag::ENTRY_FEE),
            ]];
        }

        if ($type === self::WALLET_AUCTION_CLAIM_PAYMENT) {
            return ['event' => LedgerEvent::AUCTION_CLAIM_PAID, 'lines' => [
                $this->line('debit', LedgerAccount::CUSTOMER_WALLET, $debit, $customer, LedgerTag::WALLET),
                $this->auctionClaimCreditLine(ownerType: $walletRow['auction_owner_type'] ?? null, ownerId: $walletRow['auction_owner_id'] ?? null, amount: $debit, tag: LedgerTag::WALLET),
            ]];
        }

        if ($type === self::WALLET_AUCTION_COMMISSION_PAYMENT) {
            return ['event' => LedgerEvent::AUCTION_COMMISSION_PAID, 'lines' => [
                $this->line('debit', LedgerAccount::CUSTOMER_WALLET, $debit, $customer, LedgerTag::COMMISSION),
                $this->line('credit', LedgerAccount::AUCTION_COMMISSION_REVENUE, $debit, null, LedgerTag::COMMISSION),
            ]];
        }

        return null;
    }

    private function orderContext(array $order, string $occurredAt, string $origin): array
    {
        return [
            'source' => ['order', $order['id']],
            'segment' => $order['business_module'],
            'occurred_at' => $occurredAt,
            'origin' => $origin,
            'payment_method' => $order['payment_method'],
            'transaction_ref' => $order['transaction_ref'] ?? null,
            'dimensions' => array_filter(['shop_id' => $order['shop_id'] ?? null]),
        ];
    }

    public function postRefundTaxCorrection(array $refund, string $origin = self::ORIGIN_LIVE): string
    {
        $approvedJournal = Ledger::find('refund:'.$refund['id'].':approved');

        if ($refund['seller_is'] === self::OWNER_VENDOR || $approvedJournal === null) {
            return self::RESULT_NOTHING_TO_POST;
        }

        $taxAlreadyReversed = $approvedJournal->entries()->whereHas('account', fn ($account) => $account->where('code', LedgerAccount::TAX_PAYABLE))->exists();

        if ($taxAlreadyReversed) {
            return self::RESULT_NOTHING_TO_POST;
        }

        $refundTax = $this->refundTaxShare(amount: $refund['amount'], tax: $refund['tax'] ?? 0);

        return $this->postJournal(
            event: LedgerEvent::REFUND_TAX_CORRECTED,
            key: 'refund:'.$refund['id'].':tax_corrected',
            lines: [
                $this->line('debit', LedgerAccount::TAX_PAYABLE, $refundTax, null, LedgerTag::TAX),
                $this->line('credit', LedgerAccount::INHOUSE_SALES, $refundTax, null, LedgerTag::REFUND),
            ],
            context: ['source' => ['refund', $refund['id']], 'segment' => $refund['business_module'], 'occurred_at' => $refund['refunded_at'], 'origin' => $origin, 'payment_method' => $refund['payment_method']],
        );
    }

    private function refundTaxShare(BigDecimal|int|float|string $amount, BigDecimal|int|float|string $tax): BigDecimal
    {
        $amount = Amount::of($amount);
        $tax = Amount::of($tax);

        return $tax->isGreaterThan($amount) ? $amount : $tax;
    }

    private function auctionRefundParty(array $payment): array
    {
        return [$payment['party_type'] ?? LedgerAccount::PARTY_CUSTOMER, $payment['party_id'] ?? $payment['customer_id']];
    }

    private function line(string $side, string $account, BigDecimal|int|float|string $amount, ?array $party, string $tag, ?array $reference = null): array
    {
        return ['side' => $side, 'account' => $account, 'amount' => (string) Amount::of($amount), 'party' => $party, 'tag' => $tag, 'reference' => $reference];
    }

    public function isLedgerOnAppConnection(): bool
    {
        $ledgerConnection = config('ledger.database.connection');
        $defaultConnection = config('database.default');

        if ($ledgerConnection === null || $ledgerConnection === '' || $ledgerConnection === $defaultConnection) {
            return true;
        }

        return $this->connectionTarget(connection: (string) $ledgerConnection) === $this->connectionTarget(connection: (string) $defaultConnection);
    }

    private function connectionTarget(string $connection): array
    {
        $settings = (array) config('database.connections.'.$connection, []);

        return [
            'driver' => $settings['driver'] ?? null,
            'host' => $settings['host'] ?? null,
            'port' => isset($settings['port']) ? (string) $settings['port'] : null,
            'database' => $settings['database'] ?? null,
        ];
    }

    private function getPostingBlockedResult(): ?string
    {
        if (! Ledger::isEnabled()) {
            return self::RESULT_LEDGER_DISABLED;
        }

        if ($this->isLedgerOnAppConnection()) {
            return null;
        }

        RequestMemo::remember(key: self::SEPARATE_CONNECTION_LOG_MEMO_KEY, resolver: function (): bool {
            Log::critical('LEDGER_DB_CONNECTION points at another database than the app; ledger posts are refused until it is empty or names the default connection.', [
                'ledger_connection' => config('ledger.database.connection'),
                'default_connection' => config('database.default'),
            ]);

            return true;
        });

        return self::RESULT_REFUSED;
    }

    private function reverseJournal(Journal $journal, string $reason, ?string $occurredAt = null): string
    {
        $blockedResult = $this->getPostingBlockedResult();

        if ($blockedResult !== null) {
            return $blockedResult;
        }

        $reversal = $occurredAt === null
            ? Ledger::reverse(journal: $journal, reason: $reason)
            : Ledger::reverse(journal: $journal, reason: $reason, occurredAt: $occurredAt);

        return $reversal === null ? self::RESULT_NOT_POSTED : self::RESULT_POSTED;
    }

    private function postJournal(string $event, string $key, array $lines, array $context): string
    {
        $lines = array_values(array_filter($lines, fn (array $line): bool => Amount::of($line['amount'])->isPositive()));

        if (count($lines) < 2) {
            return self::RESULT_NOTHING_TO_POST;
        }

        $blockedResult = $this->getPostingBlockedResult();

        if ($blockedResult !== null) {
            return $blockedResult;
        }

        if (Ledger::find($key) !== null) {
            return self::RESULT_ALREADY_POSTED;
        }

        $journal = Ledger::journal($event)
            ->key($key)
            ->source($context['source'])
            ->segment($context['segment'] ?? null)
            ->occurredAt($context['occurred_at'] ?? null)
            ->origin($context['origin'])
            ->paymentMethod($context['payment_method'] ?? null)
            ->transactionRef($context['transaction_ref'] ?? null)
            ->meta($context['meta'] ?? []);

        foreach ($lines as $line) {
            $journal->{$line['side']}(
                $line['account'],
                $line['amount'],
                party: $line['party'],
                tag: $line['tag'],
                reference: $line['reference'],
                dimensions: $context['dimensions'] ?? [],
            );
        }

        return $journal->post() === null ? self::RESULT_NOT_POSTED : self::RESULT_POSTED;
    }

    public function hasJournalsBetween(CarbonInterface $from, CarbonInterface $to, ?string $businessModule = null): bool
    {
        return $this->query()
            ->whereBetween('occurred_at', [$from, $to])
            ->when($businessModule !== null, fn ($query) => $query->where('segment', $businessModule))
            ->exists();
    }

    public function postOpeningBalance(string $accountCode, BigDecimal|int|float|string $amount, array $party, string $asOf): string
    {
        $value = Amount::of($amount);
        $party = [$party[0], (string) $party[1]];

        if (! $value->isPositive()) {
            return self::RESULT_NOTHING_TO_POST;
        }

        if (Ledger::find('opening:'.$accountCode.':'.implode(':', $party)) !== null) {
            return self::RESULT_ALREADY_POSTED;
        }

        $blockedResult = $this->getPostingBlockedResult();

        if ($blockedResult !== null) {
            return $blockedResult;
        }

        return Ledger::openingBalance(account: $accountCode, amount: (string) $value, party: $party, asOf: $asOf) === null ? self::RESULT_NOT_POSTED : self::RESULT_POSTED;
    }

    public function redateJournal(string $key, string $occurredAt): string
    {
        $journal = Ledger::find($key);

        if ($journal === null || $journal->occurred_at->equalTo(Carbon::parse($occurredAt)) || $journal->reversal()->exists() || Ledger::find($key.':redated') !== null) {
            return self::RESULT_NOTHING_TO_POST;
        }

        $lines = $journal->entries()->with('account')->orderBy('line_no')->get()
            ->map(fn ($entry): array => Amount::of($entry->debit)->isPositive()
                ? $this->line('debit', $entry->account->code, (string) $entry->debit, $entry->party_type === null ? null : [$entry->party_type, $entry->party_id], $entry->tag)
                : $this->line('credit', $entry->account->code, (string) $entry->credit, $entry->party_type === null ? null : [$entry->party_type, $entry->party_id], $entry->tag))
            ->all();

        $reversal = $this->reverseJournal(journal: $journal, reason: 'redated to local time', occurredAt: (string) $journal->occurred_at);

        if ($reversal !== self::RESULT_POSTED) {
            return $reversal;
        }

        return $this->postJournal(
            event: $journal->event,
            key: $key.':redated',
            lines: $lines,
            context: ['source' => [$journal->source_type, $journal->source_id], 'segment' => $journal->segment, 'occurred_at' => $occurredAt, 'origin' => self::ORIGIN_BACKFILL, 'payment_method' => $journal->payment_method, 'transaction_ref' => $journal->transaction_ref],
        );
    }

    public function postReconciliationAlignment(object $issue): string
    {
        $side = self::ALIGNMENT_SIDES[$issue->subject] ?? null;
        $difference = Amount::of($issue->difference);

        if ($side === null || $difference->isZero()) {
            return self::RESULT_NOTHING_TO_POST;
        }

        $account = explode(',', (string) $issue->accounts)[0];
        $accountSide = $difference->isPositive() ? $side : ($side === 'debit' ? 'credit' : 'debit');
        $equitySide = $accountSide === 'debit' ? 'credit' : 'debit';

        return $this->postJournal(
            event: LedgerEvent::OPENING_ALIGNMENT,
            key: 'alignment:'.$issue->reconciler.':'.$issue->subject.':'.$issue->party_type.':'.$issue->party_id.':'.$issue->difference,
            lines: [
                $this->line($accountSide, $account, $difference->abs(), [$issue->party_type, $issue->party_id], LedgerTag::OPENING),
                $this->line($equitySide, LedgerAccount::OPENING_BALANCE_EQUITY, $difference->abs(), null, LedgerTag::OPENING),
            ],
            context: ['source' => null, 'segment' => null, 'occurred_at' => now()->toDateTimeString(), 'origin' => self::ORIGIN_OPENING, 'payment_method' => null, 'meta' => ['reconciler' => $issue->reconciler, 'subject' => $issue->subject, 'old_figure' => (string) $issue->expected, 'ledger_figure' => (string) $issue->actual]],
        );
    }

    public function postUpgradeAlignment(string $accountCode, string $normalSide, BigDecimal|int|float|string $difference, ?array $party, array $meta): string
    {
        $difference = Amount::of($difference);

        if ($difference->isZero()) {
            return self::RESULT_NOTHING_TO_POST;
        }

        $accountSide = $difference->isPositive() ? $normalSide : ($normalSide === 'debit' ? 'credit' : 'debit');
        $equitySide = $accountSide === 'debit' ? 'credit' : 'debit';
        $partyKey = $party === null ? 'platform' : $party[0].':'.$party[1];

        return $this->postJournal(
            event: LedgerEvent::OPENING_ALIGNMENT,
            key: 'alignment:upgrade:'.$accountCode.':'.$partyKey,
            lines: [
                $this->line($accountSide, $accountCode, $difference->abs(), $party === null ? null : [$party[0], (string) $party[1]], LedgerTag::OPENING),
                $this->line($equitySide, LedgerAccount::OPENING_BALANCE_EQUITY, $difference->abs(), null, LedgerTag::OPENING),
            ],
            context: ['source' => null, 'segment' => null, 'occurred_at' => now()->toDateTimeString(), 'origin' => self::ORIGIN_OPENING, 'payment_method' => null, 'meta' => $meta],
        );
    }

    public function isSingleAccountIssue(object $issue): bool
    {
        return ! str_contains((string) $issue->accounts, ',');
    }

    public function getPartyBalance(string $accountCode, array $party): BigDecimal
    {
        return Ledger::balance(accounts: $accountCode, party: [$party[0], (string) $party[1]]);
    }

    public function getKeysByEvent(string $event): array
    {
        return $this->query()->where('event', $event)->pluck('idempotency_key')->all();
    }

    public function runReconciliation(): array
    {
        return Ledger::reconcile();
    }

    public function verifyBooks(): array
    {
        return Ledger::verify();
    }
}

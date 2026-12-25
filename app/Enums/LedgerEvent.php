<?php

namespace App\Enums;

enum LedgerEvent
{
    const ORDER_PAID = 'order.paid';

    const ORDER_DELIVERED = 'order.delivered';

    const ORDER_DELIVERY_MAN_EARNING = 'order.dm_earning';

    const ORDER_CANCELLED_PAID = 'order.cancelled_paid';

    const ORDER_RETURNED = 'order.returned';

    const ORDER_CANCELLED_AFTER_DELIVERY = 'order.cancelled_after_delivery';

    const ORDER_DELIVERY_CORRECTED = 'order.delivery_corrected';

    const REFUND_APPROVED = 'refund.approved';

    const REFUND_PAID_OUT = 'refund.paid_out';

    const REFUND_TAX_CORRECTED = 'refund.tax_corrected';

    const REFUND_DISCOUNT_CORRECTED = 'refund.discount_corrected';

    const REFUND_PAID_TO_WALLET = 'refund.paid_to_wallet';

    const REFUND_APPROVAL_WITHDRAWN = 'refund.approved.reversal';

    const PAYOUT_REQUESTED = 'payout.requested';

    const PAYOUT_APPROVED = 'payout.approved';

    const PAYOUT_DENIED = 'payout.denied';

    const CASH_COLLECTED = 'cash.collected';

    const CASH_COLLECTED_FROM_VENDOR = 'cash.collected_from_vendor';

    const DELIVERY_MAN_EARNING_SETTLED = 'cash.dm_earning_settled';

    const VENDOR_COMMISSION_DUE_PAID = 'cash.vendor_commission_due_paid';

    const COURIER_FEE_CHARGED = 'courier.fee_charged';

    const COURIER_COD_REMITTED = 'courier.cod_remitted';

    const WALLET_TOPUP = 'wallet.topup';

    const WALLET_ADMIN_CREDIT = 'wallet.admin_credit';

    const REFERRAL_EARNED = 'referral.earned';

    const LOYALTY_EARNED = 'loyalty.earned';

    const LOYALTY_REVERSED = 'loyalty.reversed';

    const LOYALTY_CONVERTED = 'loyalty.converted';

    const LOYALTY_CONVERSION_CORRECTED = 'loyalty.conversion_corrected';

    const WALLET_ORDER_DUE_PAID = 'order.edit_due_paid';

    const WALLET_ORDER_AMOUNT_RETURNED = 'order.edit_returned';

    const AUCTION_ENTRY_FEE = 'auction.entry_fee';

    const AUCTION_CLAIM_PAID = 'auction.claim_paid';

    const AUCTION_CLAIM_PAYMENT_WITHDRAWN = 'auction.claim_paid.reversal';

    const AUCTION_COMMISSION_PAID = 'auction.commission_paid';

    const AUCTION_PAYMENT_REFUND_DUE = 'auction.payment_refund_due';

    const AUCTION_PAYMENT_REFUNDED = 'auction.payment_refunded';

    const AUCTION_PAYMENT_REFUNDED_TO_WALLET = 'auction.payment_refunded_to_wallet';

    const AUCTION_PAYOUT = 'auction.payout';

    const AUCTION_BALANCE_TO_VENDOR_WALLET = 'auction.balance_to_vendor_wallet';

    const AUCTION_COMMISSION_OVERPAID = 'auction.commission_overpaid';

    const ORDER_EDIT_DUE_COLLECTED = 'order.edit_due_collected';

    const ORDER_EDIT_AMOUNT_REFUNDED = 'order.edit_amount_refunded';

    const OPENING_BALANCE = 'opening.balance';

    const OPENING_ALIGNMENT = 'opening.alignment';

    const CATEGORY_ORDERS = 'orders';

    const CATEGORY_REFUNDS = 'refunds';

    const CATEGORY_WALLET = 'wallet';

    const CATEGORY_LOYALTY = 'loyalty';

    const CATEGORY_WITHDRAWALS = 'withdrawals';

    const CATEGORY_CASH = 'cash';

    const CATEGORY_AUCTION = 'auction';

    const CATEGORY_ORDER_EDITS = 'order_edits';

    const CATEGORY_OPENING = 'opening';

    const CATEGORIES = [
        self::CATEGORY_ORDERS => [self::ORDER_PAID, self::ORDER_DELIVERED, self::ORDER_DELIVERY_MAN_EARNING, self::ORDER_CANCELLED_PAID, self::ORDER_RETURNED, self::ORDER_CANCELLED_AFTER_DELIVERY, self::ORDER_DELIVERY_CORRECTED],
        self::CATEGORY_ORDER_EDITS => [self::WALLET_ORDER_DUE_PAID, self::WALLET_ORDER_AMOUNT_RETURNED, self::ORDER_EDIT_DUE_COLLECTED, self::ORDER_EDIT_AMOUNT_REFUNDED],
        self::CATEGORY_REFUNDS => [self::REFUND_APPROVED, self::REFUND_PAID_TO_WALLET, self::REFUND_PAID_OUT, self::REFUND_TAX_CORRECTED, self::REFUND_DISCOUNT_CORRECTED, self::REFUND_APPROVAL_WITHDRAWN],
        self::CATEGORY_WALLET => [self::WALLET_TOPUP, self::WALLET_ADMIN_CREDIT, self::REFERRAL_EARNED],
        self::CATEGORY_LOYALTY => [self::LOYALTY_EARNED, self::LOYALTY_REVERSED, self::LOYALTY_CONVERTED, self::LOYALTY_CONVERSION_CORRECTED],
        self::CATEGORY_WITHDRAWALS => [self::PAYOUT_REQUESTED, self::PAYOUT_APPROVED, self::PAYOUT_DENIED],
        self::CATEGORY_CASH => [self::CASH_COLLECTED, self::CASH_COLLECTED_FROM_VENDOR, self::DELIVERY_MAN_EARNING_SETTLED, self::VENDOR_COMMISSION_DUE_PAID, self::COURIER_FEE_CHARGED, self::COURIER_COD_REMITTED],
        self::CATEGORY_AUCTION => [self::AUCTION_ENTRY_FEE, self::AUCTION_CLAIM_PAID, self::AUCTION_CLAIM_PAYMENT_WITHDRAWN, self::AUCTION_COMMISSION_PAID, self::AUCTION_PAYMENT_REFUND_DUE, self::AUCTION_PAYMENT_REFUNDED, self::AUCTION_PAYMENT_REFUNDED_TO_WALLET, self::AUCTION_PAYOUT, self::AUCTION_BALANCE_TO_VENDOR_WALLET, self::AUCTION_COMMISSION_OVERPAID],
        self::CATEGORY_OPENING => [self::OPENING_BALANCE, self::OPENING_ALIGNMENT],
    ];

    const WITHOUT_MONEY_MOVEMENT = [self::OPENING_BALANCE, self::OPENING_ALIGNMENT, self::PAYOUT_REQUESTED, self::PAYOUT_DENIED];

    const POINTS_ONLY = [self::LOYALTY_EARNED, self::LOYALTY_REVERSED];

    const STATUS_COMPLETED = 'completed';

    const STATUS_PROCESSING = 'processing';

    const STATUS_DENIED = 'denied';

    const AWAITING_MONEY = [self::PAYOUT_REQUESTED, self::AUCTION_PAYMENT_REFUND_DUE];

    const DENIED = [self::PAYOUT_DENIED];

    public static function statusOf(string $event): string
    {
        return match (true) {
            in_array($event, self::AWAITING_MONEY, true) => self::STATUS_PROCESSING,
            in_array($event, self::DENIED, true) => self::STATUS_DENIED,
            default => self::STATUS_COMPLETED,
        };
    }

    const REPEATS_MONEY_OF = [
        self::ORDER_DELIVERED => self::ORDER_PAID,
        self::REFUND_PAID_TO_WALLET => self::REFUND_APPROVED,
        self::REFUND_PAID_OUT => self::REFUND_APPROVED,
    ];

    public static function vendorEarningEvents(): array
    {
        return array_values(array_diff(
            array_keys(self::labels()),
            self::CATEGORIES[self::CATEGORY_WITHDRAWALS],
            self::CATEGORIES[self::CATEGORY_OPENING],
        ));
    }

    public static function labels(): array
    {
        return [
            self::ORDER_PAID => translate('Order paid online'),
            self::ORDER_DELIVERED => translate('Order delivered'),
            self::ORDER_DELIVERY_MAN_EARNING => translate('Deliveryman earning'),
            self::ORDER_CANCELLED_PAID => translate('Paid order cancelled'),
            self::ORDER_RETURNED => translate('Delivered order returned'),
            self::ORDER_CANCELLED_AFTER_DELIVERY => translate('Delivered order canceled'),
            self::ORDER_DELIVERY_CORRECTED => translate('Delivered order correction'),
            self::REFUND_APPROVED => translate('Refund approved'),
            self::REFUND_PAID_OUT => translate('Refund paid out'),
            self::REFUND_TAX_CORRECTED => translate('Refund tax correction'),
            self::REFUND_DISCOUNT_CORRECTED => translate('Refund discount correction'),
            self::REFUND_PAID_TO_WALLET => translate('Refund paid to wallet'),
            self::REFUND_APPROVAL_WITHDRAWN => translate('Refund approval withdrawn'),
            self::PAYOUT_REQUESTED => translate('Withdrawal requested'),
            self::PAYOUT_APPROVED => translate('Withdrawal approved'),
            self::PAYOUT_DENIED => translate('Withdrawal denied'),
            self::CASH_COLLECTED => translate('Cash collected from deliveryman'),
            self::CASH_COLLECTED_FROM_VENDOR => translate('Cash collected from vendor'),
            self::DELIVERY_MAN_EARNING_SETTLED => translate('Deliveryman earning settled from cash'),
            self::VENDOR_COMMISSION_DUE_PAID => translate('Vendor commission due paid'),
            self::COURIER_FEE_CHARGED => translate('Courier fee charged'),
            self::COURIER_COD_REMITTED => translate('Cash on delivery remitted by courier'),
            self::WALLET_TOPUP => translate('Money added to wallet'),
            self::WALLET_ADMIN_CREDIT => translate('Wallet credit by admin'),
            self::REFERRAL_EARNED => translate('Referral reward'),
            self::LOYALTY_EARNED => translate('Loyalty points earned'),
            self::LOYALTY_REVERSED => translate('Loyalty points taken back'),
            self::LOYALTY_CONVERTED => translate('Loyalty points converted to wallet'),
            self::LOYALTY_CONVERSION_CORRECTED => translate('Loyalty conversion correction'),
            self::WALLET_ORDER_DUE_PAID => translate('Order edit amount paid from wallet'),
            self::WALLET_ORDER_AMOUNT_RETURNED => translate('Order edit amount returned to wallet'),
            self::ORDER_EDIT_DUE_COLLECTED => translate('Order edit amount paid online'),
            self::ORDER_EDIT_AMOUNT_REFUNDED => translate('Order edit amount returned in cash or by bank'),
            self::AUCTION_ENTRY_FEE => translate('Auction entry fee'),
            self::AUCTION_CLAIM_PAID => translate('Auction claim payment'),
            self::AUCTION_CLAIM_PAYMENT_WITHDRAWN => translate('Auction claim payment withdrawn'),
            self::AUCTION_COMMISSION_PAID => translate('Auction commission payment'),
            self::AUCTION_PAYMENT_REFUND_DUE => translate('Auction payment to refund'),
            self::AUCTION_PAYMENT_REFUNDED => translate('Auction payment refunded'),
            self::AUCTION_PAYMENT_REFUNDED_TO_WALLET => translate('Auction payment refunded to wallet'),
            self::AUCTION_PAYOUT => translate('Auction payout'),
            self::AUCTION_BALANCE_TO_VENDOR_WALLET => translate('Auction balance moved to vendor wallet'),
            self::AUCTION_COMMISSION_OVERPAID => translate('Auction commission overpayment held'),
            self::OPENING_BALANCE => translate('Opening balance'),
            self::OPENING_ALIGNMENT => translate('Legacy balance alignment'),
        ];
    }

    public static function categoryLabels(): array
    {
        return [
            self::CATEGORY_ORDERS => translate('Order payments'),
            self::CATEGORY_ORDER_EDITS => translate('Order edits'),
            self::CATEGORY_REFUNDS => translate('Refunds'),
            self::CATEGORY_WALLET => translate('Wallet'),
            self::CATEGORY_LOYALTY => translate('Loyalty points'),
            self::CATEGORY_WITHDRAWALS => translate('Withdrawals'),
            self::CATEGORY_CASH => translate('Cash collection'),
            self::CATEGORY_AUCTION => translate('Auction'),
            self::CATEGORY_OPENING => translate('Opening balances'),
        ];
    }

    public static function categoryOf(?string $event): ?string
    {
        foreach (self::CATEGORIES as $category => $events) {
            if (in_array($event, $events, true)) {
                return $category;
            }
        }

        return null;
    }

    public static function label(?string $event): string
    {
        return self::labels()[(string) $event] ?? translate('Other');
    }

    public static function earningLabel(?string $event): string
    {
        return $event === self::REFUND_APPROVED ? translate('Refunded') : self::label(event: $event);
    }
}

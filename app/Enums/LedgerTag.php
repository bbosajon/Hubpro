<?php

namespace App\Enums;

enum LedgerTag
{
    const ORDER_AMOUNT = 'order_amount';

    const GOODS = 'goods';

    const COUPON = 'coupon';

    const OWNER_DISCOUNT = 'owner_discount';

    const COMMISSION = 'commission';

    const TAX = 'tax';

    const SHIPPING = 'shipping';

    const FREE_DELIVERY = 'free_delivery';

    const FREE_DELIVERY_COUPON = 'free_delivery_coupon';

    const REFERRAL = 'referral';

    const INCENTIVE = 'incentive';

    const REFUND = 'refund';

    const PAYOUT = 'payout';

    const CASH = 'cash';

    const WALLET = 'wallet';

    const BONUS = 'bonus';

    const LOYALTY = 'loyalty';

    const ENTRY_FEE = 'entry_fee';

    const OPENING = 'opening';

    const COURIER_FEE = 'courier_fee';

    public static function labels(): array
    {
        return [
            self::ORDER_AMOUNT => translate('Order amount'),
            self::GOODS => translate('Product sales'),
            self::COUPON => translate('Coupon discount'),
            self::OWNER_DISCOUNT => translate('Extra discount'),
            self::COMMISSION => translate('Commission'),
            self::TAX => translate('Tax'),
            self::SHIPPING => translate('Delivery charge'),
            self::FREE_DELIVERY => translate('Free delivery'),
            self::FREE_DELIVERY_COUPON => translate('Free delivery coupon'),
            self::REFERRAL => translate('Referral discount'),
            self::INCENTIVE => translate('Deliveryman earning'),
            self::REFUND => translate('Refund'),
            self::PAYOUT => translate('Withdrawal'),
            self::CASH => translate('Cash collection'),
            self::WALLET => translate('Wallet'),
            self::BONUS => translate('Bonus'),
            self::LOYALTY => translate('Loyalty points'),
            self::ENTRY_FEE => translate('Entry fee'),
            self::OPENING => translate('Opening balance'),
            self::COURIER_FEE => translate('Courier fee'),
        ];
    }

    public static function label(?string $tag): string
    {
        return self::labels()[(string) $tag] ?? translate('Other');
    }
}

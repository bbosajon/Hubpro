<?php

namespace App\Enums;

enum LedgerAccount
{
    const CASH_ON_HAND = '1000';

    const PAYMENT_GATEWAY_CLEARING = '1010';

    const BANK = '1020';

    const CASH_HELD_BY_VENDORS = '1100';

    const CASH_HELD_BY_DELIVERY_MEN = '1110';

    const CASH_HELD_BY_COURIERS = '1120';

    const CUSTOMER_WALLET = '2000';

    const CUSTOMER_ORDER_PREPAYMENTS = '2050';

    const PAYABLE_TO_VENDORS = '2100';

    const VENDOR_PAYOUTS_IN_PROCESS = '2101';

    const PAYABLE_TO_DELIVERY_MEN = '2110';

    const DELIVERY_MAN_PAYOUTS_IN_PROCESS = '2111';

    const PAYABLE_TO_AUCTION_OWNERS = '2120';

    const TAX_PAYABLE = '2200';

    const LOYALTY_POINTS_OWED = '2500';

    const LOYALTY_POINTS_NOT_CONVERTED = '2510';

    const OPENING_BALANCE_EQUITY = '3000';

    const REFUNDS_PAYABLE = '2600';

    const COMMISSION_REVENUE = '4000';

    const INHOUSE_SALES = '4010';

    const SHIPPING_REVENUE = '4020';

    const SUBSCRIPTION_REVENUE = '4030';

    const AUCTION_COMMISSION_REVENUE = '4100';

    const AUCTION_ENTRY_FEE_REVENUE = '4110';

    const PLATFORM_COUPON_DISCOUNTS = '5000';

    const FREE_DELIVERY_SUBSIDY = '5010';

    const REFERRAL_DISCOUNT = '5020';

    const WALLET_TOPUP_BONUS = '5100';

    const REFERRAL_EARNINGS = '5110';

    const LOYALTY_POINT_CONVERSIONS = '5120';

    const DELIVERY_MAN_CHARGES = '5200';

    const COURIER_FEES = '5210';

    const WALLET_ADJUSTMENTS = '5900';

    const PARTY_CUSTOMER = 'customer';

    const PARTY_SELLER = 'seller';

    const PARTY_DELIVERY_MAN = 'delivery_man';

    const NORMAL_DEBIT_TYPES = ['asset', 'expense'];

    public static function balanceEffect(string $accountType, float $debit, float $credit): float
    {
        return in_array($accountType, self::NORMAL_DEBIT_TYPES, true) ? $debit - $credit : $credit - $debit;
    }

    public static function commissionCodes(): array
    {
        return [self::COMMISSION_REVENUE, self::AUCTION_COMMISSION_REVENUE];
    }

    public static function revenueCodes(): array
    {
        return [self::COMMISSION_REVENUE, self::INHOUSE_SALES, self::SHIPPING_REVENUE, self::AUCTION_COMMISSION_REVENUE, self::AUCTION_ENTRY_FEE_REVENUE];
    }

    public static function labels(): array
    {
        return [
            '1000' => translate('Cash with admin'),
            '1010' => translate('Online payments received'),
            '1020' => translate('Bank payouts'),
            '1100' => translate('Cash held by vendors'),
            '1110' => translate('Cash held by deliverymen'),
            '1120' => translate('Cash held by couriers'),
            '1900' => translate('Unmatched payments'),
            '2000' => translate('Customer wallet balance'),
            '2050' => translate('Paid orders not yet delivered'),
            '2100' => translate('Owed to vendors'),
            '2101' => translate('Vendor withdrawals in process'),
            '2110' => translate('Owed to deliverymen'),
            '2111' => translate('Deliveryman withdrawals in process'),
            '2120' => translate('Owed to auction sellers'),
            '2200' => translate('Tax collected'),
            '2500' => translate('Loyalty points owed'),
            '2510' => translate('Loyalty points not yet converted'),
            '2600' => translate('Refunds to pay'),
            '3000' => translate('Opening balance'),
            '3100' => translate('Retained earnings'),
            '4000' => translate('Sales commission'),
            '4010' => translate('In-house product sales'),
            '4020' => translate('Delivery charges earned'),
            '4030' => translate('Subscription fees'),
            '4100' => translate('Auction commission'),
            '4110' => translate('Auction entry fees'),
            '5000' => translate('Discounts paid by admin'),
            '5010' => translate('Free delivery paid by admin'),
            '5020' => translate('Referral discount for new customers'),
            '5100' => translate('Wallet top-up bonus'),
            '5110' => translate('Referral rewards'),
            '5120' => translate('Loyalty points converted to wallet'),
            '5200' => translate('Deliveryman earnings'),
            '5210' => translate('Courier fees'),
            '5900' => translate('Wallet adjustments by admin'),
            '5910' => translate('Rounding differences'),
        ];
    }

    public static function label(?string $code): string
    {
        return self::labels()[(string) $code] ?? translate('Other');
    }
}

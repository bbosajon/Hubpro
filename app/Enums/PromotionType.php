<?php

namespace App\Enums;

enum PromotionType
{
    const CLEARANCE = 'clearance';

    const PRODUCT_DISCOUNT = 'product_discount';

    const CAMPAIGN = 'campaign';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return [self::CLEARANCE, self::PRODUCT_DISCOUNT, self::CAMPAIGN];
    }
}

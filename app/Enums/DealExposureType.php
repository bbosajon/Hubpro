<?php

namespace App\Enums;

enum DealExposureType
{
    const FLASH = 'flash';

    const FEATURED = 'featured';

    const DEAL_OF_THE_DAY = 'deal_of_day';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return [self::FLASH, self::FEATURED, self::DEAL_OF_THE_DAY];
    }
}

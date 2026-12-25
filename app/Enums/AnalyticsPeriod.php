<?php

namespace App\Enums;

enum AnalyticsPeriod
{
    const TODAY = 'today';

    const LAST_7_DAYS = 'last_7_days';

    const LAST_30_DAYS = 'last_30_days';

    const THIS_MONTH = 'this_month';

    const THIS_YEAR = 'this_year';

    const CUSTOM = 'custom_date';

    const INTERVAL_HOURLY = 'hourly';

    const INTERVAL_DAILY = 'daily';

    const INTERVAL_WEEKLY = 'weekly';

    const INTERVAL_MONTHLY = 'monthly';

    const INTERVAL_YEARLY = 'yearly';

    const SORT_ASC = 'asc';

    const SORT_DESC = 'desc';

    const RANK_BY_SALES = 'sales';

    const RANK_BY_QUANTITY = 'quantity';

    const ALL_MODULES = 'all';

    const SCOPE_ALL = 'all';

    const SCOPE_ADMIN = 'admin';

    const SCOPE_VENDOR = 'vendor';

    const WINDOW_CURRENT = 'current';

    const WINDOW_PREVIOUS = 'previous';

    public static function values(): array
    {
        return [self::TODAY, self::LAST_7_DAYS, self::LAST_30_DAYS, self::THIS_MONTH, self::THIS_YEAR, self::CUSTOM];
    }

    public static function intervals(): array
    {
        return [self::INTERVAL_HOURLY, self::INTERVAL_DAILY, self::INTERVAL_WEEKLY, self::INTERVAL_MONTHLY, self::INTERVAL_YEARLY];
    }
}

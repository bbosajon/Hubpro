<?php

namespace App\Enums;

enum VendorStatus
{
    const PENDING = 'pending';

    const APPROVED = 'approved';

    const REJECTED = 'rejected';

    const SUSPENDED = 'suspended';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return [self::PENDING, self::APPROVED, self::REJECTED, self::SUSPENDED];
    }

    /**
     * @return array<int, string>
     */
    public static function adminDecisions(): array
    {
        return [self::APPROVED, self::REJECTED, self::SUSPENDED];
    }
}

<?php

namespace App\Enums;

use InvalidArgumentException;

enum CacheGroup
{
    const SETTINGS = 'settings';

    const CATEGORIES = 'categories';

    const BRANDS = 'brands';

    const ATTRIBUTES = 'attributes';

    const TAXONOMY = 'taxonomy';

    const PRODUCTS = 'products';

    const SHOPS = 'shops';

    const PROMOTIONS = 'promotions';

    const CONTENT = 'content';

    const SHIPPING = 'shipping';

    const PANEL = 'panel';

    const REPORTS = 'reports';

    const VENDOR_REPORTS = 'vendor-reports';

    const WISHLIST_REPORTS = 'wishlist-reports';

    const CATALOG_REPORTS = 'catalog-reports';

    const REVIEW_REPORTS = 'review-reports';

    const CUSTOMER_REPORTS = 'customer-reports';

    const WHOLESALE = 'wholesale';

    const AUCTION = 'auction';

    const AUCTION_REPORTS = 'auction-reports';

    const AUCTION_OWNER_REPORTS = 'auction-owner-reports';

    const AI = 'ai';

    const TTL = [
        self::SETTINGS => 86400,
        self::CATEGORIES => 21600,
        self::BRANDS => 21600,
        self::ATTRIBUTES => 21600,
        self::TAXONOMY => 21600,
        self::PRODUCTS => 3600,
        self::SHOPS => 3600,
        self::PROMOTIONS => 3600,
        self::CONTENT => 3600,
        self::SHIPPING => 21600,
        self::PANEL => 60,
        self::REPORTS => 600,
        self::VENDOR_REPORTS => 600,
        self::WISHLIST_REPORTS => 600,
        self::CATALOG_REPORTS => 600,
        self::REVIEW_REPORTS => 600,
        self::CUSTOMER_REPORTS => 600,
        self::WHOLESALE => 3600,
        self::AUCTION => 21600,
        self::AUCTION_REPORTS => 600,
        self::AUCTION_OWNER_REPORTS => 600,
        self::AI => 900,
    ];

    const STALE_TTL_MULTIPLIER = 24;

    const STALE_TTL_CEILING = 604800;

    const CATALOG_GROUPS = [
        self::CATEGORIES,
        self::BRANDS,
        self::ATTRIBUTES,
        self::TAXONOMY,
    ];

    const LAST_COPY_KEPT_ACROSS_WRITES = [
        self::PRODUCTS,
        self::SHOPS,
        ...self::CATALOG_GROUPS,
    ];

    const SCOPED_GROUPS = [
        self::VENDOR_REPORTS,
        self::AUCTION_OWNER_REPORTS,
    ];

    const SCOPED_FAMILIES_CLEARED_WITH = [
        self::REPORTS => [self::VENDOR_REPORTS],
        self::AUCTION_REPORTS => [self::AUCTION_OWNER_REPORTS],
    ];

    const SCOPE_PART_SEPARATOR = '-';

    const SCOPE_SEPARATOR = ':';

    const ALL = [
        self::SETTINGS,
        self::CATEGORIES,
        self::BRANDS,
        self::ATTRIBUTES,
        self::TAXONOMY,
        self::PRODUCTS,
        self::SHOPS,
        self::PROMOTIONS,
        self::CONTENT,
        self::SHIPPING,
        self::PANEL,
        self::REPORTS,
        self::VENDOR_REPORTS,
        self::WISHLIST_REPORTS,
        self::CATALOG_REPORTS,
        self::REVIEW_REPORTS,
        self::CUSTOMER_REPORTS,
        self::WHOLESALE,
        self::AUCTION,
        self::AUCTION_REPORTS,
        self::AUCTION_OWNER_REPORTS,
        self::AI,
    ];

    public static function vendorReports(int $vendorId): string
    {
        return self::VENDOR_REPORTS.self::SCOPE_SEPARATOR.$vendorId;
    }

    public static function auctionOwnerReports(string $ownerType, int $ownerId): string
    {
        return self::AUCTION_OWNER_REPORTS.self::SCOPE_SEPARATOR.$ownerType.self::SCOPE_PART_SEPARATOR.$ownerId;
    }

    public static function reportsFor(?int $vendorId, string $adminGroup = self::REPORTS): string
    {
        return $vendorId === null ? $adminGroup : self::vendorReports(vendorId: $vendorId);
    }

    public static function ttl(string $group): int
    {
        $family = self::family($group);

        if (! isset(self::TTL[$family]) || ($family !== $group && ! in_array($family, self::SCOPED_GROUPS, true))) {
            throw new InvalidArgumentException("Unknown cache group [{$group}].");
        }

        return self::TTL[$family];
    }

    public static function family(string $group): string
    {
        return strstr($group, self::SCOPE_SEPARATOR, true) ?: $group;
    }

    public static function isScoped(string $group): bool
    {
        return self::family($group) !== $group;
    }

    public static function assertKnown(string $group): void
    {
        self::ttl($group);
    }

    public static function staleTtl(string $group): int
    {
        $ttl = self::ttl($group);

        return max($ttl, min($ttl * self::STALE_TTL_MULTIPLIER, self::STALE_TTL_CEILING));
    }
}

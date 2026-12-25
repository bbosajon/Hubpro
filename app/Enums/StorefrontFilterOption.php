<?php

namespace App\Enums;

enum StorefrontFilterOption
{
    const CATEGORIES = 'categories';

    const BRANDS = 'brands';

    const AUTHORS = 'authors';

    const PUBLISHING_HOUSES = 'publishing_houses';

    const PAGE_SIZE = 30;

    const SEARCH_MAX_LENGTH = 100;

    const LINK_CATEGORY = 'category';

    const LINK_VENDORS = 'vendors';

    const LINK_SHOP = 'shop-view';

    const LINK_FLASH_DEALS = 'flash-deals';

    const LEVEL_KEYS = ['category_id', 'sub_category_id', 'sub_sub_category_id'];

    const LEVEL_ARRAY_KEYS = ['category_ids', 'sub_category_ids', 'sub_sub_category_ids'];

    const LEVEL_COUNT_KEYS = ['product_count', 'sub_category_product_count', 'sub_sub_category_product_count'];

    const OPTION_COUNT_KEYS = [
        self::BRANDS => 'brand_products_count',
        self::AUTHORS => 'digital_product_author_count',
        self::PUBLISHING_HOUSES => 'publishing_house_products_count',
    ];

    const OPTION_VIEW_KEYS = [
        self::BRANDS => 'products_filter_brand_items',
        self::AUTHORS => 'products_filter_author_items',
        self::PUBLISHING_HOUSES => 'products_filter_publishing_house_items',
    ];

    const CATEGORY_CHILDREN_VIEW_KEY = 'products_filter_category_children';

    /**
     * @return array<int, string>
     */
    public static function types(): array
    {
        return [self::CATEGORIES, self::BRANDS, self::AUTHORS, self::PUBLISHING_HOUSES];
    }

    /**
     * @return array<int, string>
     */
    public static function linkModes(): array
    {
        return [self::LINK_CATEGORY, self::LINK_VENDORS, self::LINK_SHOP, self::LINK_FLASH_DEALS];
    }
}

<?php

namespace App\Enums;

class TranslatableFieldMap
{
    public const STORE_TRANSLATIONS = 'translations';

    public const STORE_BLOG = 'blog_translations';

    public const KEY_FROM_ROW = 'row-key';

    public const MODELS = [
        'App\Models\Product' => ['label' => 'Products', 'table' => 'products', 'store' => self::STORE_TRANSLATIONS, 'fields' => ['name' => ['name'], 'details' => ['description', 'details']]],
        'App\Models\Category' => ['label' => 'Categories', 'table' => 'categories', 'store' => self::STORE_TRANSLATIONS, 'fields' => ['name' => ['name']], 'unique' => ['business_module', 'position', 'parent_id']],
        'App\Models\Brand' => ['label' => 'Brands', 'table' => 'brands', 'store' => self::STORE_TRANSLATIONS, 'fields' => ['name' => ['name']], 'unique' => ['business_module']],
        'App\Models\Attribute' => ['label' => 'Attributes', 'table' => 'attributes', 'store' => self::STORE_TRANSLATIONS, 'fields' => ['name' => ['name']], 'unique' => ['business_module']],
        'App\Models\FlashDeal' => ['label' => 'Flash and featured deals', 'table' => 'flash_deals', 'store' => self::STORE_TRANSLATIONS, 'fields' => ['title' => ['title']]],
        'App\Models\DealOfTheDay' => ['label' => 'Deals of the day', 'table' => 'deal_of_the_days', 'store' => self::STORE_TRANSLATIONS, 'fields' => ['title' => ['title']]],
        'App\Models\NotificationMessage' => ['label' => 'Push notification messages', 'table' => 'notification_messages', 'store' => self::STORE_TRANSLATIONS, 'fields' => ['message' => [self::KEY_FROM_ROW]]],
        'App\Models\EmailTemplate' => ['label' => 'Email templates', 'table' => 'email_templates', 'store' => self::STORE_TRANSLATIONS, 'fields' => ['title' => ['title'], 'body' => ['body'], 'button_name' => ['button_name'], 'footer_text' => ['footer_text'], 'copyright_text' => ['copyright_text']]],
        'Modules\Auction\app\Models\AuctionProduct' => ['label' => 'Auction products', 'table' => 'auction_products', 'store' => self::STORE_TRANSLATIONS, 'fields' => ['name' => ['name'], 'details' => ['description', 'details']]],
        'Modules\Wholesale\app\Models\Campaign' => ['label' => 'Wholesale campaigns', 'table' => 'campaigns', 'store' => self::STORE_TRANSLATIONS, 'fields' => ['title' => ['title'], 'description' => ['description']]],
        'Modules\Wholesale\app\Models\ProductFaq' => ['label' => 'Wholesale product FAQs', 'table' => 'product_faqs', 'store' => self::STORE_TRANSLATIONS, 'fields' => ['question' => ['question'], 'answer' => ['answer']]],
        'Modules\Blog\app\Models\Blog' => ['label' => 'Blog posts', 'table' => 'blogs', 'store' => self::STORE_BLOG, 'fields' => ['title' => ['title'], 'description' => ['description']]],
        'Modules\Blog\app\Models\BlogCategory' => ['label' => 'Blog categories', 'table' => 'blog_categories', 'store' => self::STORE_BLOG, 'fields' => ['name' => ['name']], 'unique' => []],
    ];

    public const LOCALIZED_SETTINGS = [
        'wholesale_product_hero_section' => ['label' => 'Wholesale product hero section', 'fields' => ['name', 'sub_title', 'trust_section']],
        'wholesale_manufacturer_hero_section' => ['label' => 'Wholesale manufacturer hero section', 'fields' => ['name', 'sub_title', 'trust_section']],
    ];
}

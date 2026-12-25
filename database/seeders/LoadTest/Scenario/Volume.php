<?php

namespace Database\Seeders\LoadTest\Scenario;

class Volume
{
    public const STAGE_SCALES = [1 => 1.0, 2 => 5.0];

    private const STAGE_COUNTS = [
        2 => [
            'customers' => 350000,
            'guests' => 40000,
            'sellers' => 6000,
            'retail_physical_products' => 180000,
            'retail_digital_products' => 15000,
            'wholesale_products' => 55000,
            'retail_orders' => 1450000,
            'wholesale_orders' => 550000,
        ],
    ];

    private const BASE_COUNTS = [
        'customers' => 50000,
        'guests' => 10000,
        'sellers' => 1500,
        'mega_sellers' => 3,
        'admin_delivery_men' => 300,
        'vendor_delivery_men' => 100,
        'admins' => 25,
        'referrals' => 3000,
        'retail_root_categories' => 120,
        'wholesale_root_categories' => 40,
        'retail_brands' => 3000,
        'wholesale_brands' => 1000,
        'tags' => 10000,
        'authors' => 1000,
        'publishing_houses' => 200,
        'retail_physical_products' => 70000,
        'retail_digital_products' => 8000,
        'wholesale_products' => 22000,
        'product_faqs' => 25000,
        'flash_deals' => 30,
        'flash_deal_products' => 5000,
        'deals_of_the_day' => 20,
        'clearance_setups' => 40,
        'clearance_products' => 3000,
        'restock_products' => 5000,
        'restock_requests' => 15000,
        'coupons' => 1500,
        'retail_orders' => 52000,
        'wholesale_orders' => 18000,
        'cart_lines' => 25000,
        'withdraw_requests' => 5000,
        'wishlists' => 50000,
        'product_compares' => 4000,
        'product_recent_views' => 40000,
        'product_views' => 30000,
        'customer_searches' => 30000,
        'recent_searches' => 15000,
        'shop_followers' => 20000,
        'shop_recent_views' => 15000,
        'chat_conversations' => 4000,
        'support_tickets' => 3000,
        'notifications' => 300,
        'notification_seens' => 15000,
        'auction_products' => 6000,
        'auction_tags' => 2000,
        'auction_saved_products' => 8000,
        'campaigns' => 40,
        'campaign_shops' => 1500,
        'courier_shipments' => 10000,
        'courier_webhook_logs' => 5000,
        'ai_chat_sessions' => 5000,
        'blog_categories' => 25,
        'blogs' => 1000,
        'banners' => 60,
        'most_demanded' => 20,
        'emergency_contacts' => 40,
        'vendor_cash_collections' => 3000,
        'newsletter_subscriptions' => 20000,
        'contact_messages' => 3000,
        'courier_provider_addresses' => 2000,
    ];

    private const FIXED_KEYS = ['mega_sellers', 'admins', 'flash_deals', 'deals_of_the_day', 'blog_categories', 'notifications'];

    public function __construct(private readonly float $scale, private readonly array $overrides = []) {}

    public static function forStage(int $stage, array $overrides = []): self
    {
        return new self(scale: self::STAGE_SCALES[$stage] ?? 1.0, overrides: [...(self::STAGE_COUNTS[$stage] ?? []), ...$overrides]);
    }

    public static function keys(): array
    {
        return array_keys(self::BASE_COUNTS);
    }

    public function scale(): float
    {
        return $this->scale;
    }

    public function count(string $key): int
    {
        if (isset($this->overrides[$key])) {
            return $this->overrides[$key];
        }

        $base = self::BASE_COUNTS[$key];

        if (in_array($key, self::FIXED_KEYS, true)) {
            return $base;
        }

        return max((int) round($base * $this->scale), 1);
    }

    public function all(): array
    {
        $counts = [];

        foreach (array_keys(self::BASE_COUNTS) as $key) {
            $counts[$key] = $this->count($key);
        }

        return $counts;
    }
}

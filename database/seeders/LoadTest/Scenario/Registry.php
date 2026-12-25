<?php

namespace Database\Seeders\LoadTest\Scenario;

use App\Enums\BusinessModule;
use App\Enums\VendorStatus;
use App\Services\New\OrderService;
use App\Services\New\ProductService;
use App\Services\New\ShopService;
use Database\Seeders\LoadTest\LoadTestManifest;
use Database\Seeders\LoadTest\SchemaInspector;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\LazyCollection;

class Registry
{
    public const ADMIN_SELLER_ID = 1;

    public const ADMIN_DELIVERY_OWNER_ID = 0;

    private const CHUNK_SIZE = 10000;

    private const SAMPLE_ATTEMPTS = 5;

    private const SHIPPED_ORDER_STATUSES = [OrderService::STATUS_OUT_FOR_DELIVERY, OrderService::STATUS_DELIVERED, OrderService::STATUS_RETURNED, OrderService::STATUS_FAILED];

    private const TAX_PAYER_VENDOR = 'vendor';

    private const STEP_MARKER_PATH = 'load-test/step-markers.json';

    private array $cache = [];

    public function __construct(
        private readonly SchemaInspector $schema,
        private readonly LoadTestManifest $manifest,
    ) {}

    public function reset(): void
    {
        $this->cache = [];
    }

    public function connection(): Connection
    {
        return $this->schema->connection();
    }

    public function generatedCount(string $table): int
    {
        $baselineId = $this->manifest->baselineId($table);

        return $baselineId === null ? 0 : $this->schema->countAboveId($table, $baselineId);
    }

    public function hasGeneratedRows(string $table): bool
    {
        $baselineId = $this->manifest->baselineId($table);

        return $baselineId !== null && $this->schema->tableExists($table) && $this->schema->connection()->table($table)->where('id', '>', $baselineId)->exists();
    }

    public function tableExists(string $table): bool
    {
        return $this->schema->tableExists($table);
    }

    public function stepMarkers(string $builder): ?array
    {
        return $this->readAllStepMarkers()[$this->stepMarkerScope()][$builder] ?? null;
    }

    public function rememberStepMarkers(string $builder, array $markers): void
    {
        $allMarkers = $this->readAllStepMarkers();
        $allMarkers[$this->stepMarkerScope()][$builder] = (object) $markers;
        $path = storage_path('app/'.self::STEP_MARKER_PATH);

        File::ensureDirectoryExists(dirname($path));
        File::put($path, json_encode($allMarkers, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    public function forgetStepMarkers(): void
    {
        $allMarkers = $this->readAllStepMarkers();

        if (! isset($allMarkers[$this->stepMarkerScope()])) {
            return;
        }

        unset($allMarkers[$this->stepMarkerScope()]);
        File::put(storage_path('app/'.self::STEP_MARKER_PATH), json_encode($allMarkers, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    public function customerIds(): array
    {
        return $this->cache[__FUNCTION__] ??= $this->generated('users')->orderBy('id')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
    }

    public function customerJoinTimes(): array
    {
        return $this->cache[__FUNCTION__] ??= $this->generated('users')
            ->pluck('created_at', 'id')
            ->map(static fn (mixed $createdAt): int => strtotime((string) $createdAt))
            ->all();
    }

    public function guestIds(): array
    {
        return $this->cache[__FUNCTION__] ??= $this->generated('guest_users')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
    }

    public function addressesByCustomer(): array
    {
        if (isset($this->cache[__FUNCTION__])) {
            return $this->cache[__FUNCTION__];
        }

        $addresses = [];

        foreach ($this->generated('shipping_addresses')->where('is_guest', 0)->lazyById(self::CHUNK_SIZE) as $address) {
            $addresses[(int) $address->customer_id][] = (array) $address;
        }

        return $this->cache[__FUNCTION__] = $addresses;
    }

    public function approvedSellers(): array
    {
        return $this->cache[__FUNCTION__] ??= $this->schema->connection()
            ->table('sellers')
            ->join('shops', 'shops.seller_id', '=', 'sellers.id')
            ->where('sellers.id', '>', $this->baseline('sellers'))
            ->where('sellers.status', VendorStatus::APPROVED)
            ->orderBy('sellers.id')
            ->get(['sellers.id', 'shops.id as shop_id', 'sellers.sales_commission_percentage', 'sellers.wholesale_commission_percentage', 'sellers.created_at'])
            ->map(static fn (object $seller): array => [
                'id' => (int) $seller->id,
                'shop_id' => (int) $seller->shop_id,
                'commission' => (float) $seller->sales_commission_percentage,
                'wholesale_commission' => (float) $seller->wholesale_commission_percentage,
                'created_at' => strtotime((string) $seller->created_at),
            ])
            ->all();
    }

    public function allSellerIds(): array
    {
        return $this->cache[__FUNCTION__] ??= $this->generated('sellers')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
    }

    public function adminShopId(): int
    {
        return $this->cache[__FUNCTION__] ??= (int) ($this->schema->connection()->table('shops')->where('author_type', ShopService::AUTHOR_TYPE_ADMIN)->value('id') ?? 0);
    }

    public function adminIds(): array
    {
        return $this->cache[__FUNCTION__] ??= $this->schema->connection()->table('admins')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
    }

    public function deliveryMenByOwner(): array
    {
        if (isset($this->cache[__FUNCTION__])) {
            return $this->cache[__FUNCTION__];
        }

        $byOwner = [];

        foreach ($this->generated('delivery_men')->get(['id', 'seller_id']) as $deliveryMan) {
            $byOwner[(int) $deliveryMan->seller_id][] = (int) $deliveryMan->id;
        }

        return $this->cache[__FUNCTION__] = $byOwner;
    }

    public function categories(string $businessModule): array
    {
        return $this->cache[__FUNCTION__.$businessModule] ??= $this->generated('categories')
            ->where('business_module', $businessModule)
            ->orderBy('id')
            ->get(['id', 'name', 'parent_id', 'position'])
            ->map(static fn (object $category): array => (array) $category)
            ->all();
    }

    public function categoryLeaves(string $businessModule): array
    {
        if (isset($this->cache[__FUNCTION__.$businessModule])) {
            return $this->cache[__FUNCTION__.$businessModule];
        }

        $byId = array_column($this->categories($businessModule), null, 'id');
        $leaves = [];

        foreach ($byId as $category) {
            if ((int) $category['position'] !== 2) {
                continue;
            }

            $sub = $byId[$category['parent_id']];
            $root = $byId[$sub['parent_id']];
            $leaves[] = ['root' => $root, 'sub' => $sub, 'leaf' => $category];
        }

        return $this->cache[__FUNCTION__.$businessModule] = $leaves;
    }

    public function brandIds(string $businessModule): array
    {
        return $this->cache[__FUNCTION__.$businessModule] ??= $this->generated('brands')
            ->where('business_module', $businessModule)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }

    public function brandNames(string $businessModule): array
    {
        return $this->cache[__FUNCTION__.$businessModule] ??= $this->generated('brands')
            ->where('business_module', $businessModule)
            ->orderBy('id')
            ->pluck('name', 'id')
            ->all();
    }

    public function tagIds(): array
    {
        return $this->cache[__FUNCTION__] ??= $this->generated('tags')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
    }

    public function attributes(string $businessModule): array
    {
        return $this->cache[__FUNCTION__.$businessModule] ??= $this->generated('attributes')
            ->where('business_module', $businessModule)
            ->get(['id', 'name'])
            ->map(static fn (object $attribute): array => ['id' => (int) $attribute->id, 'name' => $attribute->name])
            ->all();
    }

    public function colors(): array
    {
        return $this->cache[__FUNCTION__] ??= $this->schema->connection()->table('colors')->get(['name', 'code'])->map(static fn (object $color): array => (array) $color)->all();
    }

    public function authorIds(): array
    {
        return $this->cache[__FUNCTION__] ??= $this->generated('authors')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
    }

    public function publishingHouseIds(): array
    {
        return $this->cache[__FUNCTION__] ??= $this->generated('publishing_houses')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
    }

    public function sellableProducts(string $businessModule): array
    {
        if (isset($this->cache[__FUNCTION__.$businessModule])) {
            return $this->cache[__FUNCTION__.$businessModule];
        }

        $variants = $this->variantsByProduct();
        $products = [];
        $rows = $this->generated('products')
            ->where('business_module', $businessModule)
            ->where('status', 1)
            ->where('request_status', 1)
            ->select(['id', 'business_module', 'added_by', 'user_id', 'shop_id', 'name', 'slug', 'product_type', 'category_id', 'brand_id', 'unit', 'unit_price', 'discount', 'discount_type', 'tax', 'tax_model', 'current_stock', 'minimum_order_qty', 'thumbnail', 'created_at'])
            ->lazyById(self::CHUNK_SIZE);

        foreach ($rows as $product) {
            $products[] = [
                ...(array) $product,
                'id' => (int) $product->id,
                'user_id' => (int) $product->user_id,
                'shop_id' => (int) $product->shop_id,
                'unit_price' => (float) $product->unit_price,
                'discount' => (float) $product->discount,
                'tax' => (float) $product->tax,
                'minimum_order_qty' => (int) $product->minimum_order_qty,
                'created_at' => strtotime((string) $product->created_at),
                'variants' => $variants[(int) $product->id] ?? [],
            ];
        }

        unset($this->cache['variantsByProduct']);

        return $this->cache[__FUNCTION__.$businessModule] = $products;
    }

    public function forgetSellableProducts(string $businessModule): void
    {
        unset($this->cache['sellableProducts'.$businessModule]);
    }

    public function wholesaleTiersByProduct(): array
    {
        if (isset($this->cache[__FUNCTION__])) {
            return $this->cache[__FUNCTION__];
        }

        $tiers = [];

        foreach ($this->generated('products_wholesale')->get(['product_id', 'price_setup']) as $row) {
            $setup = json_decode((string) $row->price_setup, true);
            $tiers[(int) $row->product_id] = $setup['rows'][0]['tiers'] ?? [];
        }

        return $this->cache[__FUNCTION__] = $tiers;
    }

    public function deliveredOrderLines(): LazyCollection
    {
        $firstId = $this->baseline('order_details') + 1;
        $lastId = $this->schema->maxId('order_details');

        return LazyCollection::make(function () use ($firstId, $lastId) {
            for ($fromId = $firstId; $fromId <= $lastId; $fromId += self::CHUNK_SIZE) {
                $lines = $this->schema->connection()
                    ->table('order_details')
                    ->join('orders', 'orders.id', '=', 'order_details.order_id')
                    ->whereBetween('order_details.id', [$fromId, $fromId + self::CHUNK_SIZE - 1])
                    ->where('orders.order_status', OrderService::STATUS_DELIVERED)
                    ->where('orders.is_guest', 0)
                    ->where('orders.customer_id', '>', 0)
                    ->orderBy('order_details.id')
                    ->get(['order_details.id', 'order_details.order_id', 'order_details.product_id', 'orders.customer_id', 'orders.delivery_man_id', 'orders.business_module', 'orders.updated_at']);

                foreach ($lines as $line) {
                    yield (array) $line;
                }
            }
        });
    }

    public function shippedOrderIds(): array
    {
        return $this->cache[__FUNCTION__] ??= $this->generated('orders')
            ->whereIn('order_status', self::SHIPPED_ORDER_STATUSES)
            ->where('is_guest', 0)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
    }

    public function ordersByIds(array $orderIds): array
    {
        $orders = [];

        foreach (array_chunk($orderIds, self::CHUNK_SIZE) as $chunk) {
            foreach ($this->schema->connection()->table('orders')->whereIn('id', $chunk)->get(['id', 'business_module', 'order_amount', 'shipping_cost', 'payment_method', 'order_status', 'seller_is', 'seller_id', 'created_at', 'updated_at']) as $order) {
                $orders[] = (array) $order;
            }
        }

        return $orders;
    }

    public function sampleCourierEligibleOrderIds(int $count, RandomSource $random): array
    {
        if ($count <= 0) {
            return [];
        }

        $sample = [];
        $seen = 0;
        $orders = $this->generated('orders')
            ->whereIn('order_status', self::SHIPPED_ORDER_STATUSES)
            ->whereNull('delivery_man_id')
            ->where('order_type', '!=', OrderService::SOURCE_POS)
            ->select(['id'])
            ->lazyById(self::CHUNK_SIZE);

        foreach ($orders as $order) {
            $seen++;
            $slot = $seen <= $count ? $seen : $random->int(min: 1, max: $seen);

            if ($slot <= $count) {
                $sample[$slot - 1] = (int) $order->id;
            }
        }

        return array_values($sample);
    }

    public function customerDeliveryOrders(int $count, RandomSource $random): array
    {
        $firstId = $this->baseline('orders') + 1;
        $lastId = $this->schema->maxId('orders');
        $orders = [];

        for ($attempt = 0; $attempt < self::SAMPLE_ATTEMPTS && count($orders) < $count && $lastId >= $firstId; $attempt++) {
            $candidateIds = array_map(static fn (): int => $random->int(min: $firstId, max: $lastId), range(1, min(($count - count($orders)) * 3, self::CHUNK_SIZE)));

            foreach ($this->customerDeliveryOrdersByIds(array_values(array_unique($candidateIds))) as $order) {
                $orders[] = $order;
            }
        }

        return array_slice($orders, 0, $count);
    }

    public function deliveryManJoinTimes(): array
    {
        return $this->cache[__FUNCTION__] ??= $this->generated('delivery_men')
            ->pluck('created_at', 'id')
            ->map(static fn (mixed $createdAt): int => strtotime((string) $createdAt))
            ->all();
    }

    public function variantPricesByProduct(array $productIds): array
    {
        $prices = [];

        foreach (array_chunk($productIds, self::CHUNK_SIZE) as $chunk) {
            foreach ($this->schema->connection()->table('product_stocks')->whereIn('product_id', $chunk)->get(['product_id', 'variant', 'price']) as $stock) {
                $prices[(int) $stock->product_id][(string) $stock->variant] = (float) $stock->price;
            }
        }

        return $prices;
    }

    public function variationOptionsByProduct(array $productIds): array
    {
        $options = [];

        foreach (array_chunk($productIds, self::CHUNK_SIZE) as $chunk) {
            foreach ($this->schema->connection()->table('products')->whereIn('id', $chunk)->get(['id', 'colors', 'choice_options']) as $product) {
                $options[(int) $product->id] = [
                    'colors' => json_decode((string) $product->colors, true) ?: [],
                    'choice_options' => json_decode((string) $product->choice_options, true) ?: [],
                ];
            }
        }

        return $options;
    }

    public function wholesaleCampaignProductsBySeller(): array
    {
        if (isset($this->cache[__FUNCTION__])) {
            return $this->cache[__FUNCTION__];
        }

        $bySeller = [];

        foreach ($this->sellableProducts(BusinessModule::WHOLESALE) as $product) {
            if ($product['added_by'] === ProductService::ADDED_BY_SELLER) {
                $bySeller[$product['user_id']][] = $product['id'];
            }
        }

        return $this->cache[__FUNCTION__] = $bySeller;
    }

    public function couponsByModule(string $businessModule): array
    {
        return $this->cache[__FUNCTION__.$businessModule] ??= $this->generated('coupons')
            ->where('business_module', $businessModule)
            ->where('status', 1)
            ->get(['id', 'added_by', 'coupon_type', 'title', 'code', 'coupon_bearer', 'discount_type', 'discount', 'min_purchase', 'max_discount', 'limit', 'status', 'start_date', 'expire_date'])
            ->map(static fn (object $coupon): array => (array) $coupon)
            ->all();
    }

    public function shippingMethodId(string $context): int
    {
        return $this->cache[__FUNCTION__.$context] ??= (int) ($this->schema->connection()->table('shipping_methods')->where('context', $context)->where('status', 1)->orderBy('id')->value('id') ?? 0);
    }

    public function withdrawalMethodId(): ?int
    {
        return $this->cache[__FUNCTION__] ??= $this->schema->connection()->table('withdrawal_methods')->orderBy('id')->value('id');
    }

    public function taxIds(string $businessModule): array
    {
        return $this->cache[__FUNCTION__.$businessModule] ??= $this->schema->connection()->table('taxes')->where('business_module', $businessModule)->get(['id', 'name', 'tax_rate'])->map(static fn (object $tax): array => (array) $tax)->all();
    }

    public function systemTaxSetupId(string $businessModule): ?int
    {
        return $this->cache[__FUNCTION__.$businessModule] ??= $this->schema->connection()->table('system_tax_setups')->where('business_module', $businessModule)->value('id');
    }

    public function savedValues(string $table, string $column, int $limit): array
    {
        if (! $this->schema->tableExists($table) || ! in_array($column, array_column($this->schema->columns($table), 'name'), true)) {
            return [];
        }

        return $this->schema->connection()->table($table)
            ->where('id', '<=', $this->baseline($table))
            ->whereNotNull($column)
            ->where($column, '!=', '')
            ->distinct()
            ->limit($limit)
            ->pluck($column)
            ->map(static fn (mixed $value): string => (string) $value)
            ->all();
    }

    public function baseline(string $table): int
    {
        return $this->manifest->baselineId($table) ?? $this->schema->maxId($table);
    }

    public function maxId(string $table): int
    {
        return $this->schema->maxId($table);
    }

    public function hasSellableProducts(string $businessModule): bool
    {
        return $this->cache[__FUNCTION__.$businessModule] ??= $this->generated('products')
            ->where('business_module', $businessModule)
            ->where('status', 1)
            ->where('request_status', 1)
            ->exists();
    }

    public function businessSetting(string $type): ?string
    {
        if (! array_key_exists(__FUNCTION__.$type, $this->cache)) {
            $value = $this->schema->connection()->table('business_settings')->where('type', $type)->value('value');
            $this->cache[__FUNCTION__.$type] = $value === null ? null : (string) $value;
        }

        return $this->cache[__FUNCTION__.$type];
    }

    public function sellerOrderTerms(): array
    {
        if (isset($this->cache[__FUNCTION__])) {
            return $this->cache[__FUNCTION__];
        }

        $terms = [];

        foreach ($this->generated('sellers')->select(['id', 'sales_commission_percentage', 'wholesale_commission_percentage', 'created_at'])->lazyById(self::CHUNK_SIZE) as $seller) {
            $terms[(int) $seller->id] = [
                'commission' => $seller->sales_commission_percentage === null ? null : (float) $seller->sales_commission_percentage,
                'wholesale_commission' => $seller->wholesale_commission_percentage === null ? null : (float) $seller->wholesale_commission_percentage,
                'joined_at' => strtotime((string) $seller->created_at),
            ];
        }

        return $this->cache[__FUNCTION__] = $terms;
    }

    public function activeCoupons(string $businessModule): array
    {
        return $this->cache[__FUNCTION__.$businessModule] ??= $this->schema->connection()
            ->table('coupons')
            ->where('business_module', $businessModule)
            ->where('status', 1)
            ->orderBy('id')
            ->get(['id', 'added_by', 'coupon_type', 'title', 'code', 'coupon_bearer', 'seller_id', 'customer_id', 'discount_type', 'discount', 'min_purchase', 'max_discount', 'limit', 'status', 'start_date', 'expire_date'])
            ->map(static fn (object $coupon): array => [
                ...(array) $coupon,
                'id' => (int) $coupon->id,
                'seller_id' => $coupon->seller_id === null ? null : (int) $coupon->seller_id,
                'customer_id' => (int) $coupon->customer_id,
                'discount' => (float) $coupon->discount,
                'min_purchase' => (float) $coupon->min_purchase,
                'max_discount' => (float) $coupon->max_discount,
                'limit' => (int) $coupon->limit,
                'start_date' => substr((string) $coupon->start_date, 0, 10),
                'expire_date' => substr((string) $coupon->expire_date, 0, 10),
            ])
            ->all();
    }

    public function orderTaxSetup(string $businessModule): ?array
    {
        if (array_key_exists(__FUNCTION__.$businessModule, $this->cache)) {
            return $this->cache[__FUNCTION__.$businessModule];
        }

        $connection = $this->schema->connection();
        $setup = $connection->table('system_tax_setups')
            ->where('business_module', $businessModule)
            ->where('is_active', 1)
            ->where('is_default', 1)
            ->where('tax_payer', self::TAX_PAYER_VENDOR)
            ->first();

        if ($setup === null) {
            return $this->cache[__FUNCTION__.$businessModule] = null;
        }

        $taxes = $connection->table('taxes')
            ->where('business_module', $businessModule)
            ->where('is_active', 1)
            ->where('is_default', 1)
            ->get(['id', 'name', 'tax_rate'])
            ->mapWithKeys(static fn (object $tax): array => [(int) $tax->id => ['id' => (int) $tax->id, 'name' => $tax->name, 'tax_rate' => (float) $tax->tax_rate]])
            ->all();
        $shippingTaxIds = $connection->table('tax_additional_setups')
            ->where('system_tax_setup_id', $setup->id)
            ->where('is_active', 1)
            ->pluck('tax_ids')
            ->flatMap(static fn (mixed $taxIds): array => json_decode((string) $taxIds, true) ?: [])
            ->all();
        $pickTaxes = static fn (array $taxIds): array => array_values(array_filter(array_map(static fn (mixed $taxId): ?array => $taxes[(int) $taxId] ?? null, $taxIds)));

        return $this->cache[__FUNCTION__.$businessModule] = [
            'id' => (int) $setup->id,
            'tax_type' => (string) $setup->tax_type,
            'is_included' => (bool) $setup->is_included,
            'product_taxes' => $pickTaxes(taxIds: json_decode((string) $setup->tax_ids, true) ?: []),
            'shipping_taxes' => $pickTaxes(taxIds: $shippingTaxIds),
        ];
    }

    private function customerDeliveryOrdersByIds(array $orderIds): array
    {
        return $this->schema->connection()->table('orders')
            ->whereIn('id', $orderIds)
            ->whereNotNull('delivery_man_id')
            ->where('is_guest', 0)
            ->where('customer_id', '>', 0)
            ->get(['id', 'customer_id', 'delivery_man_id', 'created_at', 'updated_at'])
            ->map(static fn (object $order): array => [
                'customer_id' => (int) $order->customer_id,
                'delivery_man_id' => (int) $order->delivery_man_id,
                'placed_at' => strtotime((string) $order->created_at),
                'updated_at' => strtotime((string) $order->updated_at),
            ])
            ->all();
    }

    private function variantsByProduct(): array
    {
        if (isset($this->cache[__FUNCTION__])) {
            return $this->cache[__FUNCTION__];
        }

        $variants = [];

        foreach ($this->generated('product_stocks')->select(['id', 'product_id', 'variant'])->lazyById(self::CHUNK_SIZE) as $stock) {
            $variants[(int) $stock->product_id][] = $stock->variant;
        }

        return $this->cache[__FUNCTION__] = $variants;
    }

    private function readAllStepMarkers(): array
    {
        $path = storage_path('app/'.self::STEP_MARKER_PATH);

        return File::exists($path) ? (json_decode(File::get($path), true) ?: []) : [];
    }

    private function stepMarkerScope(): string
    {
        return $this->schema->connection()->getName().'/'.$this->schema->databaseName();
    }

    private function generated(string $table): Builder
    {
        return $this->schema->connection()->table($table)->where($table.'.id', '>', $this->baseline($table));
    }
}

<?php

namespace Database\Seeders\LoadTest;

use App\Models\Admin;
use App\Models\DeliveryMan;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\Auth\CustomerAuthService;
use App\Services\New\Auth\DeliverymanAuthService;
use App\Services\New\Auth\VendorAuthService;
use App\Utils\LoadTest\RouteSweep;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class SweepSubjectPicker
{
    private const MASTER_ADMIN_ROLE_ID = 1;

    private readonly LoadTestManifest $manifest;

    public function __construct(private readonly string $connectionName)
    {
        $this->manifest = new LoadTestManifest(connectionName: $connectionName, databaseName: $this->connection()->getDatabaseName());
    }

    public function limitStatementTime(int $milliseconds): void
    {
        $this->connection()->statement('SET SESSION max_execution_time = '.$milliseconds);
    }

    public function pick(?array $reusedTokens = null): array
    {
        $customerId = $reusedTokens === null ? $this->getBusiestCustomerId() : $this->asId($reusedTokens['customer_id'] ?? null);
        $sellerId = $reusedTokens === null ? $this->getBusiestSellerId() : $this->asId($reusedTokens['seller_id'] ?? null);
        $deliveryManId = $reusedTokens === null ? $this->getBusiestDeliveryManId() : $this->asId($reusedTokens['delivery_man_id'] ?? null);
        $entities = $this->getBusiestEntityIds(sellerId: $sellerId, customerId: $customerId, deliveryManId: $deliveryManId);

        return [
            'customer_id' => $customerId,
            'seller_id' => $sellerId,
            'delivery_man_id' => $deliveryManId,
            'admin_id' => $this->table('admins')->where('admin_role_id', self::MASTER_ADMIN_ROLE_ID)->orderBy('id')->value('id'),
            'entities' => $entities,
            'slugs' => $this->getSlugs(entities: $entities, wholesaleProductId: $this->getMostOrderedProductId(module: 'wholesale')),
            'tokens' => array_filter($reusedTokens === null ? [
                RouteSweep::TOKEN_CUSTOMER => $this->issueToken(model: User::class, id: $customerId, issuer: CustomerAuthService::class),
                RouteSweep::TOKEN_VENDOR => $this->issueToken(model: Seller::class, id: $sellerId, issuer: VendorAuthService::class),
                RouteSweep::TOKEN_DELIVERYMAN => $this->issueToken(model: DeliveryMan::class, id: $deliveryManId, issuer: DeliverymanAuthService::class),
            ] : array_intersect_key($reusedTokens, array_flip([RouteSweep::TOKEN_CUSTOMER, RouteSweep::TOKEN_VENDOR, RouteSweep::TOKEN_DELIVERYMAN]))),
        ];
    }

    public function findSessionUsers(array $subjects): array
    {
        return array_filter([
            RouteSweep::AUDIENCE_ADMIN => $subjects['admin_id'] === null ? null : Admin::query()->find($subjects['admin_id']),
            RouteSweep::AUDIENCE_SELLER => $subjects['seller_id'] === null ? null : Seller::query()->find($subjects['seller_id']),
            RouteSweep::AUDIENCE_CUSTOMER => $subjects['customer_id'] === null ? null : User::query()->find($subjects['customer_id']),
        ]);
    }

    private function getBusiestCustomerId(): ?int
    {
        return $this->asId($this->generated('orders')
            ->where('is_guest', 0)
            ->where('customer_id', '>', 0)
            ->groupBy('customer_id')
            ->orderByRaw('COUNT(*) DESC')
            ->value('customer_id'));
    }

    private function getBusiestSellerId(): ?int
    {
        return $this->asId($this->generated('products')
            ->where('added_by', 'seller')
            ->groupBy('user_id')
            ->orderByRaw('COUNT(*) DESC')
            ->value('user_id'));
    }

    private function getBusiestDeliveryManId(): ?int
    {
        return $this->asId($this->generated('orders')
            ->whereNotNull('delivery_man_id')
            ->groupBy('delivery_man_id')
            ->orderByRaw('COUNT(*) DESC')
            ->value('delivery_man_id'));
    }

    private function getBusiestEntityIds(?int $sellerId, ?int $customerId, ?int $deliveryManId): array
    {
        $shopId = $this->asId($this->table('shops')->where('seller_id', $sellerId)->value('id'));
        $productId = $this->getMostOrderedProductId(module: 'retail');
        $auctionId = $this->asId($this->generated('auction_products')->orderByDesc('total_bids')->value('id'));
        $orderId = $this->asId($this->generated('order_details')->groupBy('order_id')->orderByRaw('COUNT(*) DESC')->value('order_id'));
        $rootCategoryId = $this->asId($this->generated('products')->groupBy('category_id')->orderByRaw('COUNT(*) DESC')->value('category_id'));
        $brandId = $this->asId($this->generated('products')->whereNotNull('brand_id')->groupBy('brand_id')->orderByRaw('COUNT(*) DESC')->value('brand_id'));
        $ticketId = $this->asId($this->table('support_ticket_convs')->groupBy('support_ticket_id')->orderByRaw('COUNT(*) DESC')->value('support_ticket_id'));
        $flashDealId = $this->asId($this->table('flash_deals')->orderBy('id')->value('id'));

        return [
            'auction' => $auctionId, 'bid' => $auctionId,
            'product' => $productId, 'products' => $productId, 'stock' => $productId, 'restock' => $productId,
            'order' => $orderId, 'orders' => $orderId, 'invoice' => $orderId,
            'category' => $rootCategoryId, 'categories' => $rootCategoryId, 'sub-category' => $rootCategoryId,
            'brand' => $brandId, 'brands' => $brandId,
            'customer' => $customerId, 'customers' => $customerId, 'user' => $customerId,
            'vendor' => $sellerId, 'vendors' => $sellerId, 'seller' => $sellerId, 'sellers' => $sellerId,
            'shop' => $shopId, 'shops' => $shopId, 'shopview' => $shopId,
            'delivery-man' => $deliveryManId, 'deliveryman' => $deliveryManId, 'delivery-men' => $deliveryManId,
            'coupon' => $this->latestId('coupons'),
            'campaign' => $this->asId($this->table('campaign_shops')->groupBy('campaign_id')->orderByRaw('COUNT(*) DESC')->value('campaign_id')),
            'refund' => $this->latestId('refund_requests'),
            'review' => $this->latestId('reviews'),
            'ticket' => $ticketId, 'support-ticket' => $ticketId,
            'blog' => $this->latestId('blogs'),
            'deal' => $flashDealId, 'flash-deal' => $flashDealId,
            'withdraw' => $this->latestId('withdraw_requests'),
            'attribute' => $this->latestId('attributes'),
            'banner' => $this->asId($this->table('banners')->orderBy('id')->value('id')),
            'notification' => $this->latestId('notifications'),
            'employee' => $this->latestId('admins'),
            'chat' => $customerId, 'message' => $customerId,
        ];
    }

    private function getSlugs(array $entities, ?int $wholesaleProductId): array
    {
        return [
            'product' => $this->table('products')->where('id', $entities['product'])->value('slug'),
            'wholesale-product' => $this->table('products')->where('id', $wholesaleProductId)->value('slug'),
            'auction' => $this->table('auction_products')->where('id', $entities['auction'])->value('slug'),
            'category' => $this->table('categories')->where('id', $entities['category'])->value('slug'),
            'brand' => $this->table('brands')->where('id', $entities['brand'])->value('slug'),
            'shop' => $this->table('shops')->where('id', $entities['shop'])->value('slug'),
            'blog' => $this->table('blogs')->orderByDesc('id')->value('slug'),
            'campaign' => $this->table('campaigns')->orderByDesc('id')->value('slug'),
            'deal' => $this->table('flash_deals')->orderBy('id')->value('slug'),
        ];
    }

    private function getMostOrderedProductId(string $module): ?int
    {
        return $this->asId($this->generated('products')
            ->where('business_module', $module)
            ->where('status', 1)
            ->orderByDesc('order_count')
            ->value('id'));
    }

    private function issueToken(string $model, ?int $id, string $issuer): ?string
    {
        $account = $id === null ? null : $model::query()->find($id);

        return $account === null ? null : app($issuer)->issueAccessToken($account);
    }

    private function latestId(string $table): ?int
    {
        return $this->asId($this->table($table)->orderByDesc('id')->value('id'));
    }

    private function generated(string $table): Builder
    {
        return $this->table($table)->where('id', '>', $this->manifest->baselineId($table) ?? 0);
    }

    private function table(string $table): Builder
    {
        return $this->connection()->table($table);
    }

    private function asId(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }

    private function connection(): Connection
    {
        return DB::connection($this->connectionName);
    }
}

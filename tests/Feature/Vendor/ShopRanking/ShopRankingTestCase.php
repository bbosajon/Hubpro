<?php

namespace Tests\Feature\Vendor\ShopRanking;

use App\Enums\BusinessModule;
use App\Models\Order;
use App\Models\Product;
use App\Models\Review;
use App\Models\Seller;
use App\Models\Shop;
use App\Models\User;
use App\Utils\RequestMemo;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Bootstrap\BootProviders;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Modules\Wholesale\app\Models\ProductWholesale;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Api\Support\TestDatabase;
use Tests\Feature\Concerns\ResolvesShopFigures;
use Tests\TestCase;

#[Group('serial')]
abstract class ShopRankingTestCase extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment {
        tolerateModuleFileRedeclarations as private tolerateRedeclarations;
        useApiTestEnvironment as private useTestEnvironment;
    }
    use ResolvesShopFigures;

    protected const NAME_PROBE = 'Zqxrank';

    protected const PRIORITY_SETTINGS = ['top_vendor_list_priority', 'vendor_list_priority'];

    protected const DEFAULT_PASSWORD = 'ShopRanking#1';

    protected ?array $priority = null;

    private int $sequence = 0;

    private ?int $reviewerId = null;

    public function createApplication()
    {
        if ($this->priority !== null) {
            ini_set('display_errors', '0');
            ini_set('log_errors', '0');
        }

        $this->useTestEnvironment();

        $app = require TestDatabase::basePath().'/bootstrap/app.php';

        $this->tolerateRedeclarations($app);

        $app->beforeBootstrapping(BootProviders::class, function ($app): void {
            if ($this->priority === null) {
                return;
            }

            $connection = $app->make('db')->connection();
            $connection->beginTransaction();
            $this->storePriority($connection, $this->priority);
        });

        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        $this->priority = $this->bootPriority();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    protected function bootPriority(): ?array
    {
        return null;
    }

    protected function useVendorPriority(array $priority): void
    {
        $this->storePriority($this->app->make('db')->connection(), $priority);

        Cache::flush();
    }

    private function storePriority(ConnectionInterface $connection, array $priority): void
    {
        $encoded = json_encode($priority);

        foreach (self::PRIORITY_SETTINGS as $type) {
            $id = $connection->table('business_settings')->where('type', $type)->value('id');

            if ($id === null) {
                $connection->table('business_settings')->insert(['type' => $type, 'value' => $encoded, 'created_at' => now(), 'updated_at' => now()]);

                continue;
            }

            $connection->table('business_settings')->where('id', $id)->update(['value' => $encoded, 'updated_at' => now()]);
        }
    }

    protected function seedSeller(string $status = 'approved', bool $verified = false): Seller
    {
        $token = $this->token();

        $seller = new Seller;
        $seller->forceFill([
            'f_name' => 'Rank',
            'l_name' => 'Seller',
            'phone' => '01'.random_int(100000000, 999999999),
            'email' => 'rank-'.$token.'@example.test',
            'password' => bcrypt(self::DEFAULT_PASSWORD),
            'status' => $status,
            'is_verified' => $verified ? 1 : 0,
        ])->save();

        return $seller;
    }

    protected function seedShop(string $name, string $status = 'approved', bool $verified = false, array $attributes = []): Shop
    {
        $seller = $this->seedSeller(status: $status, verified: $verified);

        $shop = new Shop;
        $shop->forceFill([
            'seller_id' => $seller->id,
            'author_type' => 'vendor',
            'name' => $name,
            'slug' => Str::slug($name).'-'.$this->token(),
            'address' => 'Rank street',
            'contact' => '01000000000',
            'banner' => '',
            ...$attributes,
        ])->save();

        return $shop->setRelation('seller', $seller);
    }

    protected function seedProduct(Shop $shop, string $module, array $ratings = [], ?float $discount = null, ?int $categoryId = null): Product
    {
        $token = $this->token();

        $product = new Product;
        $product->forceFill([
            'business_module' => $module,
            'user_id' => $shop->seller_id,
            'shop_id' => $shop->id,
            'added_by' => 'seller',
            'name' => 'Rank product '.$token,
            'code' => 'RNK'.$token,
            'slug' => 'rank-product-'.$token,
            'category_id' => $categoryId ?? 0,
            'category_ids' => json_encode($categoryId === null ? [] : [['id' => (string) $categoryId, 'position' => 1]]),
            'product_type' => 'physical',
            'status' => 1,
            'request_status' => 1,
            'unit_price' => 10,
            'min_qty' => 1,
            'current_stock' => 100,
        ])->save();

        if ($discount !== null) {
            ProductWholesale::query()->create(['product_id' => $product->id, 'discount_percentage' => $discount]);
        }

        foreach ($ratings as $rating) {
            $this->seedReview(product: $product, rating: $rating);
        }

        return $product;
    }

    protected function seedReview(Product $product, int $rating): Review
    {
        $review = new Review;
        $review->forceFill([
            'id' => (int) Review::query()->withoutGlobalScopes()->max('id') + random_int(1000, 9000),
            'product_id' => $product->id,
            'customer_id' => $this->reviewerId(),
            'rating' => $rating,
            'status' => 1,
            'comment' => 'Rank review',
        ])->save();

        return $review;
    }

    protected function seedOrders(Shop $shop, string $module, int $count): void
    {
        for ($index = 0; $index < $count; $index++) {
            $order = new Order;
            $order->forceFill([
                'seller_id' => $shop->seller_id,
                'seller_is' => 'seller',
                'business_module' => $module,
                'order_type' => 'default_type',
                'order_group_id' => 'rank-'.$this->token(),
                'order_status' => 'delivered',
                'payment_status' => 'paid',
            ])->save();
        }
    }

    protected function seedRetailStock(Shop $shop, array $reviewGroups, int $orders = 0): void
    {
        foreach ($reviewGroups as $ratings) {
            $this->seedProduct(shop: $shop, module: BusinessModule::RETAIL, ratings: $ratings);
        }

        $this->seedOrders(shop: $shop, module: BusinessModule::RETAIL, count: $orders);
    }

    protected function seedWholesaleStock(Shop $shop, array $productGroups, int $orders = 0): void
    {
        foreach ($productGroups as $group) {
            $this->seedProduct(
                shop: $shop,
                module: BusinessModule::WHOLESALE,
                ratings: $group['ratings'] ?? [],
                discount: $group['discount'] ?? 0.0,
                categoryId: $group['category'] ?? null,
            );
        }

        $this->seedOrders(shop: $shop, module: BusinessModule::WHOLESALE, count: $orders);
    }

    protected function seedCast(): array
    {
        $cast = [
            'A' => $this->seedShop(name: self::NAME_PROBE.' Zenith', attributes: ['vacation_status' => 1, 'vacation_duration_type' => 'until_change', 'vacation_modules' => [BusinessModule::WHOLESALE]]),
            'B' => $this->seedShop(name: self::NAME_PROBE.' alpha', verified: true),
            'C' => $this->seedShop(name: self::NAME_PROBE.' Midway', attributes: ['temporary_close' => 1]),
            'D' => $this->seedShop(name: self::NAME_PROBE.' Bravo', attributes: ['vacation_status' => 1, 'vacation_duration_type' => 'until_change']),
            'E' => $this->seedShop(name: self::NAME_PROBE.' Echo', verified: true, attributes: ['wholesale_temporary_close' => 1]),
            'F' => $this->seedShop(name: self::NAME_PROBE.' Delta', status: 'pending'),
            'G' => $this->seedShop(name: self::NAME_PROBE.' Gamma', verified: true),
        ];

        $this->seedRetailStock($cast['A'], [[5, 4], [4], [], [], []], orders: 2);
        $this->seedRetailStock($cast['B'], [[5, 5, 5, 2]], orders: 5);
        $this->seedRetailStock($cast['C'], [[3, 2], []], orders: 1);
        $this->seedRetailStock($cast['D'], [[1], [], [], []]);
        $this->seedRetailStock($cast['E'], [[4, 4, 4], [4, 4], [5]], orders: 3);
        $this->seedRetailStock($cast['F'], [[5]]);
        $this->seedOrders(shop: $cast['G'], module: BusinessModule::RETAIL, count: 4);

        $this->seedWholesaleStock($cast['A'], [['ratings' => [2], 'discount' => 5.0, 'category' => 9001], ['discount' => 0.0]], orders: 4);
        $this->seedWholesaleStock($cast['B'], [['ratings' => [5, 4, 4, 5, 3], 'discount' => 30.0, 'category' => 9002], ['discount' => 10.0], ['discount' => 0.0]], orders: 1);
        $this->seedWholesaleStock($cast['C'], [['ratings' => [4, 4, 4], 'discount' => 0.0]], orders: 2);
        $this->seedWholesaleStock($cast['E'], [['ratings' => [5, 5], 'discount' => 50.0, 'category' => 9002], ['discount' => 0.0], ['discount' => 0.0], ['discount' => 0.0]], orders: 3);
        $this->seedWholesaleStock($cast['F'], [['ratings' => [5], 'discount' => 99.0]]);

        return $cast;
    }

    protected function ownOrder(iterable $result, array $cast): array
    {
        $ids = array_map(static fn (Shop $shop): int => $shop->id, $cast);
        $labels = array_flip($ids);
        $ordered = [];

        foreach ($result as $item) {
            $id = is_object($item) ? (int) $item->id : (int) $item;

            if (isset($labels[$id])) {
                $ordered[] = $labels[$id];
            }
        }

        return $ordered;
    }

    protected function ownIds(array $cast, string ...$labels): array
    {
        return array_map(static fn (string $label): int => $cast[$label]->id, $labels);
    }

    protected function token(): string
    {
        return Str::lower(Str::random(8)).(++$this->sequence);
    }

    private function reviewerId(): int
    {
        $this->reviewerId ??= (int) User::query()->orderBy('id')->value('id');

        return $this->reviewerId;
    }
}

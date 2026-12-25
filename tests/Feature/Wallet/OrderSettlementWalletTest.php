<?php

namespace Tests\Feature\Wallet;

use App\Enums\BusinessModule;
use App\Enums\LedgerAccount;
use App\Events\OrderStatusEvent;
use App\Models\Admin;
use App\Models\DeliveryMan;
use App\Models\Order;
use App\Models\Product;
use App\Models\Seller;
use App\Models\User;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\OrderService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Wholesale\app\Enums\OrderActor;
use Modules\Wholesale\app\Services\OrderStatusService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Wholesale\Concerns\InteractsWithWholesaleAddon;
use Tests\TestCase;

class OrderSettlementWalletTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleAddon;

    private const IN_HOUSE_SELLER_ID = 1;

    private const ADMIN_ACTOR_ID = 0;

    private const ENTRY_ADMIN_WEB = 'admin web';

    private const ENTRY_VENDOR_WEB = 'vendor web';

    private const ENTRY_VENDOR_API = 'vendor api';

    private const ENTRY_DELIVERYMAN_API = 'deliveryman api';

    private const ENTRY_WHOLESALE_LISTENER = 'wholesale listener';

    private const ORDER_AMOUNT = 100;

    private const LINE_PRICE = 50;

    private const LINE_QUANTITY = 2;

    private const ADMIN_COMMISSION = 5;

    private const SELLER_WALLET_COLUMNS = ['total_earning', 'commission_given', 'collected_cash', 'delivery_charge_earned', 'total_tax_collected', 'pending_withdraw', 'withdrawn'];

    private const EXPECTED_VENDOR_ORDER_SELLER_DELTAS = [
        'total_earning' => self::ORDER_AMOUNT - self::ADMIN_COMMISSION,
        'commission_given' => self::ADMIN_COMMISSION,
        'collected_cash' => 0,
        'delivery_charge_earned' => 0,
        'total_tax_collected' => 0,
        'pending_withdraw' => 0,
        'withdrawn' => 0,
    ];

    private ?DeliveryMan $deliveryMan = null;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();

        Cache::flush();
        RequestMemo::flush();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[DataProvider('adminShippedVendorOrderEntryPoints')]
    public function test_delivering_a_vendor_order_credits_the_seller_wallet_by_the_exact_settlement_deltas(string $entryPoint): void
    {
        $seller = $this->approvedSeller();
        $order = $this->createOrder(seller: $seller, businessModule: $this->businessModuleFor(entryPoint: $entryPoint));
        $before = $this->sellerWallet(sellerId: $seller->id);

        $this->deliver(entryPoint: $entryPoint, order: $order, seller: $seller);

        $this->assertSame(self::EXPECTED_VENDOR_ORDER_SELLER_DELTAS, $this->walletDeltas(before: $before, after: $this->sellerWallet(sellerId: $seller->id)), $entryPoint);
        $this->assertSame(1, DB::table('order_transactions')->where(['order_id' => $order->id, 'status' => 'disburse'])->count(), $entryPoint);
    }

    #[DataProvider('vendorOrderEntryPoints')]
    public function test_delivering_a_vendor_order_books_the_admin_commission_once(string $entryPoint): void
    {
        $seller = $this->approvedSeller();
        $order = $this->createOrder(seller: $seller, businessModule: $this->businessModuleFor(entryPoint: $entryPoint));

        $this->deliver(entryPoint: $entryPoint, order: $order, seller: $seller);

        $this->assertSame((float) self::ADMIN_COMMISSION, $this->adminLedgerCredit(order: $order, accountCode: LedgerAccount::COMMISSION_REVENUE), $entryPoint);
        $this->assertSame(0.0, $this->adminLedgerCredit(order: $order, accountCode: LedgerAccount::INHOUSE_SALES), $entryPoint);
    }

    #[DataProvider('inHouseOrderEntryPoints')]
    public function test_delivering_an_in_house_order_leaves_every_seller_wallet_untouched(string $entryPoint): void
    {
        $order = $this->createOrder(seller: null, businessModule: $this->businessModuleFor(entryPoint: $entryPoint));
        $before = $this->allSellerWalletTotals();

        $this->deliver(entryPoint: $entryPoint, order: $order, seller: null);

        $this->assertSame($before, $this->allSellerWalletTotals(), $entryPoint);
        $this->assertSame(1, DB::table('order_transactions')->where(['order_id' => $order->id, 'seller_is' => 'admin', 'status' => 'disburse'])->count(), $entryPoint);
    }

    #[DataProvider('inHouseOrderEntryPoints')]
    public function test_delivering_an_in_house_order_books_the_whole_sale_to_the_admin(string $entryPoint): void
    {
        $order = $this->createOrder(seller: null, businessModule: $this->businessModuleFor(entryPoint: $entryPoint));

        $this->deliver(entryPoint: $entryPoint, order: $order, seller: null);

        $this->assertSame((float) self::ORDER_AMOUNT, $this->adminLedgerCredit(order: $order, accountCode: LedgerAccount::INHOUSE_SALES), $entryPoint);
        $this->assertSame(0.0, $this->adminLedgerCredit(order: $order, accountCode: LedgerAccount::COMMISSION_REVENUE), $entryPoint);
    }

    public function test_settlement_writes_no_admin_wallet_row(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('admin_wallets')) {
            $this->markTestSkipped('admin_wallets was archived by the ledger migration.');
        }

        $seller = $this->approvedSeller();
        $vendorOrder = $this->createOrder(seller: $seller, businessModule: BusinessModule::RETAIL);
        $inHouseOrder = $this->createOrder(seller: null, businessModule: BusinessModule::RETAIL);
        $before = DB::table('admin_wallets')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();

        $this->deliver(entryPoint: self::ENTRY_ADMIN_WEB, order: $vendorOrder, seller: $seller);
        $this->deliver(entryPoint: self::ENTRY_ADMIN_WEB, order: $inHouseOrder, seller: null);

        $this->assertSame($before, DB::table('admin_wallets')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all());
    }

    public static function vendorOrderEntryPoints(): array
    {
        return [
            self::ENTRY_ADMIN_WEB => [self::ENTRY_ADMIN_WEB],
            self::ENTRY_VENDOR_WEB => [self::ENTRY_VENDOR_WEB],
            self::ENTRY_VENDOR_API => [self::ENTRY_VENDOR_API],
            self::ENTRY_DELIVERYMAN_API => [self::ENTRY_DELIVERYMAN_API],
            self::ENTRY_WHOLESALE_LISTENER => [self::ENTRY_WHOLESALE_LISTENER],
        ];
    }

    public static function adminShippedVendorOrderEntryPoints(): array
    {
        return self::inHouseOrderEntryPoints();
    }

    public static function inHouseOrderEntryPoints(): array
    {
        return [
            self::ENTRY_ADMIN_WEB => [self::ENTRY_ADMIN_WEB],
            self::ENTRY_DELIVERYMAN_API => [self::ENTRY_DELIVERYMAN_API],
            self::ENTRY_WHOLESALE_LISTENER => [self::ENTRY_WHOLESALE_LISTENER],
        ];
    }

    private function businessModuleFor(string $entryPoint): string
    {
        if ($entryPoint !== self::ENTRY_WHOLESALE_LISTENER) {
            return BusinessModule::RETAIL;
        }

        $this->skipUnlessWholesaleAddonPublished();

        return BusinessModule::WHOLESALE;
    }

    private function deliver(string $entryPoint, Order $order, ?Seller $seller): void
    {
        Queue::fake();
        Event::fake([OrderStatusEvent::class]);

        if ($entryPoint === self::ENTRY_WHOLESALE_LISTENER) {
            $result = app(OrderStatusService::class)->changeStatus(
                orderId: $order->id,
                orderStatus: OrderService::STATUS_DELIVERED,
                actorType: OrderActor::ADMIN,
                actorId: self::ADMIN_ACTOR_ID,
                sellerId: null,
            );

            $this->assertNull($result['blocker'], $entryPoint);
        } else {
            if (in_array($entryPoint, [self::ENTRY_VENDOR_WEB, self::ENTRY_VENDOR_API], true)) {
                Order::query()->whereKey($order->id)->update(['shipping_responsibility' => OrderService::SHIPPING_RESPONSIBILITY_SELLERWISE]);
            }

            $response = match ($entryPoint) {
                self::ENTRY_ADMIN_WEB => $this->actingAs($this->admin(), 'admin')->postJson(route('admin.retail.orders.status'), ['id' => $order->id, 'order_status' => OrderService::STATUS_DELIVERED]),
                self::ENTRY_VENDOR_WEB => $this->actingAs($seller, 'seller')->postJson(route('vendor.retail.orders.status'), ['id' => $order->id, 'order_status' => OrderService::STATUS_DELIVERED]),
                self::ENTRY_VENDOR_API => $this->putJson('api/v6/seller/orders/'.$order->id.'/status', ['order_status' => OrderService::STATUS_DELIVERED], $this->sellerHeaders($this->withAuthToken(seller: $seller))),
                self::ENTRY_DELIVERYMAN_API => $this->putJson('api/v6/delivery-man/orders/'.$order->id.'/status', ['status' => OrderService::STATUS_DELIVERED], $this->deliveryManHeaders($this->deliveryMan())),
            };

            $response->assertOk();
        }

        $this->assertSame(OrderService::STATUS_DELIVERED, $order->refresh()->order_status, $entryPoint);
    }

    private function adminLedgerCredit(Order $order, string $accountCode): float
    {
        $net = DB::table('ledger_entries')
            ->join('ledger_journals', 'ledger_journals.id', '=', 'ledger_entries.journal_id')
            ->join('ledger_accounts', 'ledger_accounts.id', '=', 'ledger_entries.account_id')
            ->where('ledger_journals.idempotency_key', app(LedgerPostingService::class)->orderDeliveredKey(orderId: $order->id))
            ->where('ledger_accounts.code', $accountCode)
            ->selectRaw('COALESCE(SUM(ledger_entries.credit - ledger_entries.debit), 0) as net')
            ->value('net');

        return round((float) $net, 2);
    }

    private function sellerWallet(int $sellerId): array
    {
        $wallet = DB::table('seller_wallets')->where('seller_id', $sellerId)->first();

        return array_combine(self::SELLER_WALLET_COLUMNS, array_map(fn (string $column): float => (float) ($wallet->{$column} ?? 0), self::SELLER_WALLET_COLUMNS));
    }

    private function walletDeltas(array $before, array $after): array
    {
        return array_map(fn (string $column): int|float => $this->roundedDelta(amount: $after[$column] - $before[$column]), array_combine(self::SELLER_WALLET_COLUMNS, self::SELLER_WALLET_COLUMNS));
    }

    private function roundedDelta(float $amount): int|float
    {
        $rounded = round($amount, 2);

        return $rounded == (int) $rounded ? (int) $rounded : $rounded;
    }

    private function allSellerWalletTotals(): array
    {
        return array_map(
            fn (string $column): float => round((float) DB::table('seller_wallets')->sum($column), 2),
            array_combine(self::SELLER_WALLET_COLUMNS, self::SELLER_WALLET_COLUMNS),
        );
    }

    private function createOrder(?Seller $seller, string $businessModule): Order
    {
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'business_module' => $businessModule,
            'customer_id' => $this->createCustomer()->id,
            'is_guest' => 0,
            'seller_id' => $seller?->id ?? self::IN_HOUSE_SELLER_ID,
            'seller_is' => $seller === null ? 'admin' : 'seller',
            'order_type' => 'default_type',
            'order_group_id' => 'settlement-wallet-'.Str::lower(Str::random(16)),
            'order_status' => OrderService::STATUS_OUT_FOR_DELIVERY,
            'payment_status' => OrderService::PAYMENT_STATUS_UNPAID,
            'payment_method' => OrderService::PAYMENT_METHOD_CASH_ON_DELIVERY,
            'order_amount' => self::ORDER_AMOUNT,
            'admin_commission' => $seller === null ? 0 : self::ADMIN_COMMISSION,
            'shipping_cost' => 0,
            'is_shipping_free' => 0,
            'shipping_responsibility' => 'inhouse_shipping',
            'discount_amount' => 0,
            'discount_type' => null,
            'coupon_code' => null,
            'extra_discount' => 0,
            'refer_and_earn_discount' => 0,
            'edit_due_amount' => 0,
            'edit_return_amount' => 0,
            'delivery_man_id' => $this->deliveryMan()->id,
            'deliveryman_charge' => 0,
            'is_pause' => 0,
            'verification_status' => 1,
            'created_at' => now(),
        ])->save();

        $product = $this->requireFixture(Product::query()->withoutGlobalScopes()->where('product_type', 'physical')->orderBy('id')->first(), 'physical product');

        DB::table('order_details')->insert([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'seller_id' => $order->seller_id,
            'product_details' => json_encode(['id' => $product->id, 'name' => 'Settlement fixture', 'product_type' => 'physical']),
            'qty' => self::LINE_QUANTITY,
            'price' => self::LINE_PRICE,
            'tax' => 0,
            'discount' => 0,
            'tax_model' => 'exclude',
            'delivery_status' => 'pending',
            'payment_status' => 'unpaid',
            'variant' => '',
            'is_stock_decreased' => 1,
            'refund_request' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $order;
    }

    private function createCustomer(): User
    {
        $template = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $customer = $template->replicate();
        $customer->forceFill([
            'email' => 'settlement-wallet-'.Str::lower(Str::random(12)).'@example.test',
            'phone' => '01'.random_int(100000000, 999999999),
            'referral_code' => Str::upper(Str::random(10)),
            'referred_by' => null,
            'loyalty_point' => 0,
            'wallet_balance' => 0,
            'is_active' => 1,
        ])->save();

        return $customer;
    }

    private function deliveryMan(): DeliveryMan
    {
        if ($this->deliveryMan === null) {
            $this->deliveryMan = new DeliveryMan;
            $this->deliveryMan->forceFill([
                'seller_id' => 0,
                'f_name' => 'Settlement',
                'l_name' => 'Rider',
                'phone' => '01'.random_int(100000000, 999999999),
                'email' => 'settlement-rider-'.Str::lower(Str::random(10)).'@example.test',
                'password' => bcrypt(Str::random(16)),
                'is_active' => 1,
                'auth_token' => Str::random(50),
            ])->save();
        }

        return $this->deliveryMan;
    }

    private function withAuthToken(Seller $seller): Seller
    {
        $seller->forceFill(['auth_token' => Str::random(50)])->save();

        return $seller->fresh();
    }

    private function approvedSeller(): Seller
    {
        return $this->requireFixture(
            Seller::query()
                ->where('status', 'approved')
                ->where('id', '!=', self::IN_HOUSE_SELLER_ID)
                ->whereHas('shops', fn ($shops) => $shops->where('author_type', 'vendor'))
                ->orderBy('id')
                ->first(),
            'approved seller with a vendor shop',
        );
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }
}

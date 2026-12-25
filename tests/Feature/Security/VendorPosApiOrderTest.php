<?php

namespace Tests\Feature\Security;

use App\Models\Seller;
use App\Services\New\BusinessSettingService;
use App\Services\New\WalletTransactionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorPosApiOrderTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const VENDOR = 1;

    private const VENDOR_PRODUCT = 6;

    private const OTHER_VENDOR = 2;

    private const CUSTOMER = 2;

    private const STARTING_STOCK = 50;

    private const STARTING_WALLET = 100000;

    private const ORDER_ENDPOINT = 'api/v6/seller/pos/orders';

    private const TAX_ENDPOINT = 'api/v6/seller/pos/tax-amount';

    private Seller $seller;

    private int $otherVendorProduct;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();

        $this->requireFixture(DB::table('users')->where('id', self::CUSTOMER)->first(), 'a registered customer');
        DB::table('products')->where('id', self::VENDOR_PRODUCT)->update(['current_stock' => self::STARTING_STOCK]);
        $this->otherVendorProduct = $this->insertOtherVendorProduct();
        DB::table('users')->where('id', self::CUSTOMER)->update(['wallet_balance' => self::STARTING_WALLET]);
        DB::table('sellers')->where('id', self::VENDOR)->update(['pos_status' => 1, 'auth_token' => Str::random(50)]);
        app(BusinessSettingService::class)->updateOrInsert(params: ['type' => 'seller_pos'], data: ['value' => 1]);
        app(BusinessSettingService::class)->updateOrInsert(params: ['type' => BusinessSettingService::WALLET_STATUS], data: ['value' => 1]);

        $this->seller = Seller::query()->findOrFail(self::VENDOR);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_wallet_payment_is_refused_for_a_registered_customer_and_nothing_moves(): void
    {
        $ordersBefore = $this->orderCount();
        $earningBefore = $this->vendorTotalEarning();

        $this->placeOrder([
            'customer_id' => self::CUSTOMER,
            'payment_method' => 'wallet',
            'modified_cart' => $this->taxedCart(quantity: 1),
        ])->assertUnprocessable()->assertJsonPath('errors.0.error_code', 'payment_method');

        $this->assertSame($ordersBefore, $this->orderCount());
        $this->assertSame(self::STARTING_STOCK, $this->stock(self::VENDOR_PRODUCT));
        $this->assertEqualsWithDelta(self::STARTING_WALLET, $this->walletBalance(), 0.001);
        $this->assertEqualsWithDelta($earningBefore, $this->vendorTotalEarning(), 0.001);
    }

    public function test_a_negative_paid_amount_cannot_credit_the_customer_wallet(): void
    {
        $ordersBefore = $this->orderCount();

        $response = $this->placeOrder([
            'customer_id' => self::CUSTOMER,
            'payment_method' => 'wallet',
            'paid_amount' => -5000,
            'modified_cart' => [$this->line(quantity: 1, discountedPrice: 0.01)],
        ]);

        $this->assertNotSame(200, $response->status());
        $this->assertSame($ordersBefore, $this->orderCount());
        $this->assertEqualsWithDelta(self::STARTING_WALLET, $this->walletBalance(), 0.001);
    }

    public function test_a_tampered_line_price_is_refused_and_nothing_is_written(): void
    {
        $ordersBefore = $this->orderCount();
        $earningBefore = $this->vendorTotalEarning();

        $response = $this->placeOrder([
            'customer_id' => self::CUSTOMER,
            'payment_method' => 'card',
            'paid_amount' => 0.01,
            'modified_cart' => [$this->line(quantity: 1, discountedPrice: 0.01)],
        ]);

        $response->assertStatus(409)->assertJsonPath('identical_code', 'pos_order_cart_changed_409');
        $this->assertSame($ordersBefore, $this->orderCount());
        $this->assertSame(self::STARTING_STOCK, $this->stock(self::VENDOR_PRODUCT));
        $this->assertEqualsWithDelta(self::STARTING_WALLET, $this->walletBalance(), 0.001);
        $this->assertEqualsWithDelta($earningBefore, $this->vendorTotalEarning(), 0.001);
    }

    public function test_a_card_payment_charges_the_server_total_not_the_posted_paid_amount(): void
    {
        $modifiedCart = $this->taxedCart(quantity: 2);
        $serverTotal = $this->cartTotal($modifiedCart);

        $response = $this->placeOrder([
            'customer_id' => self::CUSTOMER,
            'payment_method' => 'card',
            'paid_amount' => self::STARTING_WALLET,
            'modified_cart' => $modifiedCart,
        ]);

        $response->assertOk()->assertJsonPath('identical_code', 'pos_order_placed_200');
        $order = DB::table('orders')->where('id', $response->json('content.data.order_id'))->first();
        $this->assertEqualsWithDelta($serverTotal, (float) $order->order_amount, 0.01);
        $this->assertEqualsWithDelta($serverTotal, (float) $order->paid_amount, 0.01);
        $this->assertEqualsWithDelta(self::STARTING_WALLET, $this->walletBalance(), 0.001);
        $this->assertSame(self::STARTING_STOCK - 2, $this->stock(self::VENDOR_PRODUCT));
    }

    public function test_a_negative_quantity_is_refused_and_stock_is_untouched(): void
    {
        $ordersBefore = $this->orderCount();

        $this->placeOrder([
            'customer_id' => 0,
            'payment_method' => 'cash',
            'paid_amount' => 0,
            'modified_cart' => [$this->line(quantity: -5, discountedPrice: 60)],
        ])->assertUnprocessable();

        $this->assertSame($ordersBefore, $this->orderCount());
        $this->assertSame(self::STARTING_STOCK, $this->stock(self::VENDOR_PRODUCT));
    }

    public function test_a_fractional_quantity_is_refused(): void
    {
        $this->placeOrder([
            'customer_id' => 0,
            'payment_method' => 'cash',
            'paid_amount' => 100,
            'modified_cart' => [$this->line(quantity: 1.5, discountedPrice: 60)],
        ])->assertUnprocessable();

        $this->assertSame(self::STARTING_STOCK, $this->stock(self::VENDOR_PRODUCT));
    }

    public function test_a_negative_extra_discount_is_refused(): void
    {
        $this->placeOrder([
            'customer_id' => self::CUSTOMER,
            'payment_method' => 'card',
            'extra_discount' => -5000,
            'extra_discount_type' => 'amount',
            'modified_cart' => $this->taxedCart(quantity: 1),
        ])->assertUnprocessable();

        $this->assertEqualsWithDelta(self::STARTING_WALLET, $this->walletBalance(), 0.001);
    }

    public function test_a_cash_payment_below_the_total_is_refused(): void
    {
        $ordersBefore = $this->orderCount();

        $this->placeOrder([
            'customer_id' => 0,
            'payment_method' => 'cash',
            'paid_amount' => 1,
            'modified_cart' => $this->taxedCart(quantity: 1),
        ])->assertUnprocessable()->assertJsonPath('identical_code', 'pos_order_paid_amount_short_422');

        $this->assertSame($ordersBefore, $this->orderCount());
    }

    public function test_a_wallet_payment_is_refused_for_a_walk_in_customer(): void
    {
        $ordersBefore = $this->orderCount();

        $this->placeOrder([
            'customer_id' => 0,
            'payment_method' => 'wallet',
            'modified_cart' => $this->taxedCart(quantity: 1),
        ])->assertUnprocessable();

        $this->assertSame($ordersBefore, $this->orderCount());
    }

    public function test_more_than_the_stock_is_refused(): void
    {
        $ordersBefore = $this->orderCount();

        $this->placeOrder([
            'customer_id' => 0,
            'payment_method' => 'cash',
            'modified_cart' => $this->taxedCart(quantity: self::STARTING_STOCK + 1),
        ])->assertForbidden()->assertJsonPath('identical_code', 'pos_order_product_unavailable_403');

        $this->assertSame($ordersBefore, $this->orderCount());
        $this->assertSame(self::STARTING_STOCK, $this->stock(self::VENDOR_PRODUCT));
    }

    public function test_another_vendors_product_is_refused(): void
    {
        $ordersBefore = $this->orderCount();

        $this->placeOrder([
            'customer_id' => 0,
            'payment_method' => 'cash',
            'paid_amount' => 100,
            'modified_cart' => [[...$this->line(quantity: 1, discountedPrice: 50), 'id' => $this->otherVendorProduct]],
        ])->assertForbidden()->assertJsonPath('identical_code', 'pos_order_product_unavailable_403');

        $this->assertSame($ordersBefore, $this->orderCount());
        $this->assertSame(self::STARTING_STOCK, $this->stock($this->otherVendorProduct));
    }

    public function test_a_valid_cash_order_keeps_the_tendered_amount_and_the_response_shape(): void
    {
        $modifiedCart = $this->taxedCart(quantity: 3);
        $serverTotal = $this->cartTotal($modifiedCart);
        $tendered = ceil($serverTotal) + 10;

        $response = $this->placeOrder([
            'customer_id' => 0,
            'payment_method' => 'cash',
            'paid_amount' => $tendered,
            'modified_cart' => $modifiedCart,
        ]);

        $response->assertOk()
            ->assertJsonPath('identical_code', 'pos_order_placed_200')
            ->assertJsonStructure(['content' => ['data' => ['order_id']]]);
        $order = DB::table('orders')->where('id', $response->json('content.data.order_id'))->first();
        $this->assertSame(self::VENDOR, (int) $order->seller_id);
        $this->assertEqualsWithDelta($serverTotal, (float) $order->order_amount, 0.01);
        $this->assertEqualsWithDelta(currencyConverter(amount: $tendered), (float) $order->paid_amount, 0.01);
        $this->assertSame(self::STARTING_STOCK - 3, $this->stock(self::VENDOR_PRODUCT));
        $this->assertSame([self::VENDOR_PRODUCT], DB::table('order_details')->where('order_id', $order->id)->pluck('product_id')->map(fn ($id) => (int) $id)->all());
    }

    public function test_a_taxed_line_of_several_items_charges_its_tax_once(): void
    {
        $response = $this->postJson(self::TAX_ENDPOINT, ['cart' => [['id' => self::VENDOR_PRODUCT, 'quantity' => 2]]], $this->sellerHeaders($this->seller))->assertOk();
        $lineTax = (float) $response->json('content.data.total_tax_amount');
        $modifiedCart = $this->taxedCart(quantity: 2);
        $expectedTotal = array_sum(array_map(static fn (array $line): float => $line['discounted_price'] * $line['quantity'], $modifiedCart)) + $lineTax;
        $this->assertGreaterThan(0, $lineTax);

        $placed = $this->placeOrder([
            'customer_id' => 0,
            'payment_method' => 'cash',
            'paid_amount' => round($expectedTotal, 2),
            'modified_cart' => $modifiedCart,
        ])->assertOk();

        $orderId = $placed->json('content.data.order_id');
        $this->assertEqualsWithDelta($expectedTotal, (float) DB::table('orders')->where('id', $orderId)->value('order_amount'), 0.01);
        $this->assertEqualsWithDelta($lineTax, (float) DB::table('order_details')->where('order_id', $orderId)->sum('tax'), 0.01);
    }

    public function test_the_order_takes_its_id_from_its_own_insert_without_a_reserved_blank_row(): void
    {
        $modifiedCart = $this->taxedCart(quantity: 1);
        $orderWrites = [];
        DB::listen(function ($query) use (&$orderWrites): void {
            if (preg_match('/^(insert into|delete from) `orders`/i', $query->sql)) {
                $orderWrites[] = $query->sql;
            }
        });

        $response = $this->placeOrder([
            'customer_id' => 0,
            'payment_method' => 'cash',
            'paid_amount' => ceil($this->cartTotal($modifiedCart)) + 1,
            'modified_cart' => $modifiedCart,
        ]);

        $response->assertOk()->assertJsonPath('identical_code', 'pos_order_placed_200');
        $this->assertCount(1, $orderWrites);
        $this->assertStringStartsWith('insert into', $orderWrites[0]);
        $orderId = (int) $response->json('content.data.order_id');
        $this->assertSame((int) DB::table('orders')->max('id'), $orderId);
        $this->assertSame(1, DB::table('order_details')->where('order_id', $orderId)->count());
    }

    public function test_the_wallet_ledger_refuses_a_non_positive_debit_and_a_negative_credit(): void
    {
        $walletTransactionService = app(WalletTransactionService::class);
        $rowsBefore = DB::table('wallet_transactions')->count();

        foreach ([-5000.0, 0.0] as $amount) {
            $this->assertNull($walletTransactionService->createWalletEntry(
                customerId: self::CUSTOMER,
                currentBalance: self::STARTING_WALLET,
                amount: $amount,
                transactionType: WalletTransactionService::TRANSACTION_TYPE_ORDER_PLACE,
                isAmountInUsd: true,
            ));
        }

        $this->assertNull($walletTransactionService->createWalletEntry(
            customerId: self::CUSTOMER,
            currentBalance: self::STARTING_WALLET,
            amount: -5000.0,
            transactionType: WalletTransactionService::TRANSACTION_TYPE_ORDER_REFUND,
            isAmountInUsd: true,
        ));

        $this->assertSame($rowsBefore, DB::table('wallet_transactions')->count());
    }

    private function insertOtherVendorProduct(): int
    {
        $product = (array) DB::table('products')->where('id', self::VENDOR_PRODUCT)->first();
        unset($product['id']);

        return (int) DB::table('products')->insertGetId([
            ...$product,
            'user_id' => self::OTHER_VENDOR,
            'added_by' => 'seller',
            'slug' => 'other-vendor-'.Str::lower(Str::random(10)),
            'current_stock' => self::STARTING_STOCK,
        ]);
    }

    private function line(int|float $quantity, float $discountedPrice): array
    {
        return [
            'id' => self::VENDOR_PRODUCT,
            'quantity' => $quantity,
            'price' => $discountedPrice,
            'discounted_price' => $discountedPrice,
            'discount' => 0,
            'applied_tax_amount' => 0,
        ];
    }

    private function taxedCart(int $quantity): array
    {
        $response = $this->postJson(self::TAX_ENDPOINT, ['cart' => [['id' => self::VENDOR_PRODUCT, 'quantity' => $quantity]]], $this->sellerHeaders($this->seller))->assertOk();

        return array_map(static fn (array $line): array => array_intersect_key($line, array_flip([
            'id', 'quantity', 'price', 'discounted_price', 'discount', 'applied_tax_amount', 'coupon_discount', 'extra_discount', 'variant', 'variant_key',
        ])), $response->json('content.data.modified_cart'));
    }

    private function cartTotal(array $modifiedCart): float
    {
        return array_sum(array_map(static fn (array $line): float => $line['discounted_price'] * $line['quantity'] + $line['applied_tax_amount'] - ($line['coupon_discount'] ?? 0) - ($line['extra_discount'] ?? 0), $modifiedCart));
    }

    private function placeOrder(array $payload): TestResponse
    {
        return $this->postJson(self::ORDER_ENDPOINT, $payload, $this->sellerHeaders($this->seller));
    }

    private function orderCount(): int
    {
        return DB::table('orders')->count();
    }

    private function stock(int $productId): int
    {
        return (int) DB::table('products')->where('id', $productId)->value('current_stock');
    }

    private function walletBalance(): float
    {
        return (float) DB::table('users')->where('id', self::CUSTOMER)->value('wallet_balance');
    }

    private function vendorTotalEarning(): float
    {
        return (float) DB::table('seller_wallets')->where('seller_id', self::VENDOR)->value('total_earning');
    }
}

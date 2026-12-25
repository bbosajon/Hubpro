<?php

namespace Tests\Feature\Analytics\Concerns;

use App\Enums\BusinessModule;
use App\Enums\LedgerAccount;
use App\Enums\LedgerTag;
use App\Http\Requests\Shared\Analytics\FilterRequest;
use App\Models\Seller;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

trait VendorReportFixtureTrait
{
    private const FIXTURE_SELLER_ID = 990771;

    private const FIXTURE_OTHER_SELLER_ID = 990772;

    private const FIXTURE_NOW = '2031-05-31 12:00:00';

    private const FIXTURE_CURRENT_DATE = '2031-05-20 10:00:00';

    private const FIXTURE_LATER_DATE = '2031-05-25 10:00:00';

    private const FIXTURE_PREVIOUS_DATE = '2031-04-20 10:00:00';

    private const FIXTURE_PRODUCT_ID = 9907711;

    private const FIXTURE_LOW_STOCK_PRODUCT_ID = 9907712;

    private const FIXTURE_OUT_OF_STOCK_PRODUCT_ID = 9907713;

    private const FIXTURE_RETAIL_VARIATION_PRODUCT_ID = 9907714;

    private const FIXTURE_WHOLESALE_VARIATION_PRODUCT_ID = 9907715;

    private const FIXTURE_WHOLESALE_OUT_PRODUCT_ID = 9907716;

    private const FIXTURE_DIGITAL_PRODUCT_ID = 9907717;

    private const FIXTURE_OTHER_VENDOR_PRODUCT_ID = 9907718;

    private const FIXTURE_FIRST_ORDER_ID = 99077100;

    private const FIXTURE_CATEGORY_FASHION_ID = 9907801;

    private const FIXTURE_CATEGORY_GADGETS_ID = 9907802;

    private const FIXTURE_TAX_ADDED_ORDER_ID = self::FIXTURE_FIRST_ORDER_ID;

    private const FIXTURE_TAX_INCLUDED_ORDER_ID = self::FIXTURE_FIRST_ORDER_ID + 1;

    private const FIXTURE_TAX_MIXED_WHOLESALE_ORDER_ID = self::FIXTURE_FIRST_ORDER_ID + 2;

    private const FIXTURE_TAX_PREVIOUS_ORDER_ID = self::FIXTURE_FIRST_ORDER_ID + 9;

    private const FIXTURE_TAX_OTHER_VENDOR_ORDER_ID = self::FIXTURE_FIRST_ORDER_ID + 11;

    private const FIXTURE_UNTAXED_ORDER_ID = self::FIXTURE_FIRST_ORDER_ID + 12;

    private const FIXTURE_WITHDRAWAL_METHOD_ID = 9907801;

    private const FIXTURE_PENDING_WITHDRAWAL_ID = 9907811;

    private const FIXTURE_APPROVED_WITHDRAWAL_ID = 9907812;

    private const FIXTURE_DENIED_WITHDRAWAL_ID = 9907813;

    private const FIXTURE_OLD_DENIED_WITHDRAWAL_ID = 9907814;

    private const FIXTURE_OLD_PENDING_WITHDRAWAL_ID = 9907815;

    private const FIXTURE_OTHER_VENDOR_WITHDRAWAL_ID = 9907816;

    private const FIXTURE_DELIVERY_MAN_WITHDRAWAL_ID = 9907817;

    private int $nextFixtureOrderId = self::FIXTURE_FIRST_ORDER_ID;

    private function seedVendorReportFixture(bool $withLedger): Seller
    {
        Carbon::setTestNow(self::FIXTURE_NOW);

        foreach ([self::FIXTURE_SELLER_ID, self::FIXTURE_OTHER_SELLER_ID] as $sellerId) {
            DB::table('sellers')->insert([
                'id' => $sellerId,
                'f_name' => 'Report',
                'l_name' => 'Vendor',
                'email' => "report-{$sellerId}@example.test",
                'phone' => "0170{$sellerId}",
                'password' => 'x',
                'status' => 'approved',
                'stock_limit' => 10,
                'created_at' => self::FIXTURE_PREVIOUS_DATE,
                'updated_at' => self::FIXTURE_PREVIOUS_DATE,
            ]);
            DB::table('shops')->insert([
                'seller_id' => $sellerId,
                'name' => "Report shop {$sellerId}",
                'slug' => "report-shop-{$sellerId}",
                'address' => 'a',
                'contact' => 'c',
                'banner' => 'b',
                'author_type' => 'seller',
                'created_at' => self::FIXTURE_PREVIOUS_DATE,
                'updated_at' => self::FIXTURE_PREVIOUS_DATE,
            ]);
        }

        DB::table('seller_wallets')->insert([
            'seller_id' => self::FIXTURE_SELLER_ID,
            'total_earning' => 8250,
            'withdrawn' => 1200,
            'commission_given' => 0,
            'pending_withdraw' => 0,
            'delivery_charge_earned' => 0,
            'collected_cash' => 300,
            'total_tax_collected' => 0,
        ]);

        $this->seedFixtureProduct(id: self::FIXTURE_PRODUCT_ID, name: 'Report speaker', currentStock: 50);
        $this->seedFixtureProduct(id: self::FIXTURE_LOW_STOCK_PRODUCT_ID, name: 'Report low stock', currentStock: 4);
        $this->seedFixtureProduct(id: self::FIXTURE_OUT_OF_STOCK_PRODUCT_ID, name: 'Report out of stock', currentStock: 0);

        $this->seedFixtureVariationProducts();

        foreach ([
            ['status' => 'delivered', 'amount' => 200, 'date' => self::FIXTURE_CURRENT_DATE, 'module' => BusinessModule::RETAIL, 'qty' => 2],
            ['status' => 'delivered', 'amount' => 300, 'date' => self::FIXTURE_LATER_DATE, 'module' => BusinessModule::RETAIL, 'qty' => 3],
            ['status' => 'delivered', 'amount' => 500, 'date' => self::FIXTURE_LATER_DATE, 'module' => BusinessModule::WHOLESALE, 'qty' => 5],
            ['status' => 'pending', 'amount' => 80, 'date' => self::FIXTURE_CURRENT_DATE, 'module' => BusinessModule::RETAIL, 'qty' => 1],
            ['status' => 'confirmed', 'amount' => 60, 'date' => self::FIXTURE_CURRENT_DATE, 'module' => BusinessModule::RETAIL, 'qty' => 1],
            ['status' => 'out_for_delivery', 'amount' => 40, 'date' => self::FIXTURE_CURRENT_DATE, 'module' => BusinessModule::WHOLESALE, 'qty' => 1],
            ['status' => 'canceled', 'amount' => 70, 'date' => self::FIXTURE_CURRENT_DATE, 'module' => BusinessModule::RETAIL, 'qty' => 1],
            ['status' => 'failed', 'amount' => 50, 'date' => self::FIXTURE_CURRENT_DATE, 'module' => BusinessModule::RETAIL, 'qty' => 1],
            ['status' => 'returned', 'amount' => 90, 'date' => self::FIXTURE_CURRENT_DATE, 'module' => BusinessModule::RETAIL, 'qty' => 1],
            ['status' => 'delivered', 'amount' => 250, 'date' => self::FIXTURE_PREVIOUS_DATE, 'module' => BusinessModule::RETAIL, 'qty' => 2],
            ['status' => 'canceled', 'amount' => 30, 'date' => self::FIXTURE_PREVIOUS_DATE, 'module' => BusinessModule::RETAIL, 'qty' => 1],
        ] as $order) {
            $this->seedFixtureOrder(sellerId: self::FIXTURE_SELLER_ID, order: $order);
        }

        $this->seedFixtureOrder(sellerId: self::FIXTURE_OTHER_SELLER_ID, order: ['status' => 'delivered', 'amount' => 7777, 'date' => self::FIXTURE_CURRENT_DATE, 'module' => BusinessModule::RETAIL, 'qty' => 7]);

        DB::table('refund_requests')->insert([
            'order_details_id' => DB::table('order_details')->where('order_id', self::FIXTURE_FIRST_ORDER_ID)->value('id'),
            'customer_id' => 1,
            'status' => 'approved',
            'amount' => 40,
            'product_id' => self::FIXTURE_PRODUCT_ID,
            'order_id' => self::FIXTURE_FIRST_ORDER_ID,
            'refund_reason' => 'fixture',
            'created_at' => self::FIXTURE_LATER_DATE,
            'updated_at' => self::FIXTURE_LATER_DATE,
        ]);

        foreach ([
            ['order_id' => self::FIXTURE_FIRST_ORDER_ID, 'seller_amount' => 170, 'commission' => 30, 'date' => self::FIXTURE_CURRENT_DATE],
            ['order_id' => self::FIXTURE_FIRST_ORDER_ID + 1, 'seller_amount' => 255, 'commission' => 45, 'date' => self::FIXTURE_LATER_DATE],
            ['order_id' => self::FIXTURE_FIRST_ORDER_ID + 9, 'seller_amount' => 210, 'commission' => 40, 'date' => self::FIXTURE_PREVIOUS_DATE],
        ] as $transaction) {
            DB::table('order_transactions')->insert([
                'seller_id' => self::FIXTURE_SELLER_ID,
                'order_id' => $transaction['order_id'],
                'order_amount' => $transaction['seller_amount'] + $transaction['commission'],
                'seller_amount' => $transaction['seller_amount'],
                'admin_commission' => $transaction['commission'],
                'received_by' => 'seller',
                'status' => 'disburse',
                'delivery_charge' => 0,
                'tax' => 5,
                'customer_id' => 1,
                'seller_is' => 'seller',
                'delivered_by' => 'seller',
                'payment_method' => 'cash_on_delivery',
                'transaction_id' => 'fixture-'.$transaction['order_id'],
                'created_at' => $transaction['date'],
                'updated_at' => $transaction['date'],
            ]);
        }

        $this->seedFixtureWithdrawals();

        if ($withLedger) {
            $this->seedFixtureLedgerEntries(date: self::FIXTURE_CURRENT_DATE, module: BusinessModule::RETAIL, goods: 500, commission: 75, coupon: 20);
            $this->seedFixtureLedgerEntries(date: self::FIXTURE_LATER_DATE, module: BusinessModule::WHOLESALE, goods: 500, commission: 50, coupon: 0);
            $this->seedFixtureLedgerEntries(date: self::FIXTURE_PREVIOUS_DATE, module: BusinessModule::RETAIL, goods: 250, commission: 40, coupon: 0);
        }

        return Seller::query()->findOrFail(self::FIXTURE_SELLER_ID);
    }

    private function seedFixtureVariationProducts(): void
    {
        $this->seedFixtureProduct(id: self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID, name: 'Report retail variations', currentStock: 6);
        DB::table('products_retail')->insert([
            'product_id' => self::FIXTURE_RETAIL_VARIATION_PRODUCT_ID,
            'variation' => json_encode([
                ['type' => 'M-Black', 'price' => 25, 'sku' => 'RV-M', 'qty' => 2],
                ['type' => 'L-Black', 'price' => 27.5, 'sku' => 'RV-L', 'qty' => 4],
            ]),
        ]);
        $this->seedFixtureProduct(id: self::FIXTURE_WHOLESALE_VARIATION_PRODUCT_ID, name: 'Report wholesale variations', currentStock: 8, module: BusinessModule::WHOLESALE);

        foreach ([['W-Red', 'WV-R', 5], ['W-Blue', 'WV-B', 3], ['W-Green', 'WV-G', 0]] as [$variant, $sku, $qty]) {
            DB::table('product_stocks')->insert(['product_id' => self::FIXTURE_WHOLESALE_VARIATION_PRODUCT_ID, 'variant' => $variant, 'sku' => $sku, 'price' => 0, 'qty' => $qty]);
        }

        $this->seedFixtureProduct(id: self::FIXTURE_WHOLESALE_OUT_PRODUCT_ID, name: 'Report wholesale out', currentStock: 0, module: BusinessModule::WHOLESALE);
        $this->seedFixtureProduct(id: self::FIXTURE_DIGITAL_PRODUCT_ID, name: 'Report digital', currentStock: 0, productType: 'digital');
        $this->seedFixtureProduct(id: self::FIXTURE_OTHER_VENDOR_PRODUCT_ID, name: 'Report other vendor', currentStock: 1, userId: self::FIXTURE_OTHER_SELLER_ID);

        $restockId = DB::table('restock_products')->insertGetId([
            'product_id' => self::FIXTURE_LOW_STOCK_PRODUCT_ID,
            'variant' => '',
            'created_at' => self::FIXTURE_CURRENT_DATE,
            'updated_at' => self::FIXTURE_CURRENT_DATE,
        ]);

        foreach ([1, 2] as $customerId) {
            DB::table('restock_product_customers')->insert(['restock_product_id' => $restockId, 'customer_id' => $customerId]);
        }
    }

    private function seedFixtureProduct(int $id, string $name, int $currentStock, string $module = BusinessModule::RETAIL, string $productType = 'physical', int $userId = self::FIXTURE_SELLER_ID): void
    {
        DB::table('products')->insert([
            'id' => $id,
            'added_by' => 'seller',
            'user_id' => $userId,
            'name' => $name,
            'slug' => Str::slug($name).'-'.$id,
            'product_type' => $productType,
            'code' => 'CODE-'.$id,
            'category_ids' => '[]',
            'category_id' => null,
            'unit' => 'pc',
            'unit_price' => 100,
            'current_stock' => $currentStock,
            'thumbnail' => 'fixture.png',
            'business_module' => $module,
            'status' => 1,
            'request_status' => 1,
            'created_at' => self::FIXTURE_PREVIOUS_DATE,
            'updated_at' => self::FIXTURE_PREVIOUS_DATE,
        ]);
    }

    private function seedFixtureOrder(int $sellerId, array $order): void
    {
        $orderId = $this->nextFixtureOrderId++;

        DB::table('orders')->insert([
            'id' => $orderId,
            'customer_id' => 1,
            'is_guest' => 0,
            'seller_id' => $sellerId,
            'seller_is' => 'seller',
            'order_status' => $order['status'],
            'payment_status' => 'paid',
            'payment_method' => 'cash_on_delivery',
            'order_type' => 'default_type',
            'order_amount' => $order['amount'],
            'business_module' => $order['module'],
            'created_at' => $order['date'],
            'updated_at' => $order['date'],
        ]);
        DB::table('order_details')->insert([
            'order_id' => $orderId,
            'product_id' => self::FIXTURE_PRODUCT_ID,
            'seller_id' => $sellerId,
            'qty' => $order['qty'],
            'price' => $order['amount'] / $order['qty'],
            'tax' => 0,
            'discount' => 0,
            'delivery_status' => $order['status'],
            'payment_status' => 'paid',
            'created_at' => $order['date'],
            'updated_at' => $order['date'],
        ]);
    }

    private function seedFixtureTaxData(): void
    {
        foreach ([[self::FIXTURE_CATEGORY_FASHION_ID, 'Report fashion'], [self::FIXTURE_CATEGORY_GADGETS_ID, 'Report gadgets']] as [$categoryId, $name]) {
            DB::table('categories')->insert(['id' => $categoryId, 'name' => $name, 'slug' => Str::slug($name), 'icon' => 'x.png', 'parent_id' => 0, 'position' => 0]);
        }

        $this->seedFixtureOrder(sellerId: self::FIXTURE_SELLER_ID, order: ['status' => 'delivered', 'amount' => 100, 'date' => self::FIXTURE_CURRENT_DATE, 'module' => BusinessModule::RETAIL, 'qty' => 1]);
        $shopId = fn (int $sellerId): int => (int) DB::table('shops')->where('seller_id', $sellerId)->value('id');

        DB::table('order_transactions')->where('seller_id', self::FIXTURE_SELLER_ID)->update(['shop_id' => $shopId(self::FIXTURE_SELLER_ID)]);
        DB::table('order_transactions')->where('order_id', self::FIXTURE_TAX_INCLUDED_ORDER_ID)->update(['tax' => 7]);

        foreach ([
            [self::FIXTURE_TAX_MIXED_WHOLESALE_ORDER_ID, self::FIXTURE_SELLER_ID, 500, 20, self::FIXTURE_LATER_DATE],
            [self::FIXTURE_TAX_OTHER_VENDOR_ORDER_ID, self::FIXTURE_OTHER_SELLER_ID, 7777, 9, self::FIXTURE_CURRENT_DATE],
            [self::FIXTURE_UNTAXED_ORDER_ID, self::FIXTURE_SELLER_ID, 100, 0, self::FIXTURE_CURRENT_DATE],
        ] as [$orderId, $sellerId, $amount, $tax, $date]) {
            DB::table('order_transactions')->insert([
                'seller_id' => $sellerId,
                'shop_id' => $shopId($sellerId),
                'order_id' => $orderId,
                'order_amount' => $amount,
                'seller_amount' => $amount,
                'admin_commission' => 0,
                'received_by' => 'seller',
                'status' => 'disburse',
                'delivery_charge' => 0,
                'tax' => $tax,
                'customer_id' => 1,
                'seller_is' => 'seller',
                'delivered_by' => 'seller',
                'payment_method' => 'cash_on_delivery',
                'transaction_id' => 'fixture-'.$orderId,
                'created_at' => $date,
                'updated_at' => $date,
            ]);
        }

        $this->seedFixtureOrderDetailTax(orderId: self::FIXTURE_TAX_ADDED_ORDER_ID, tax: 5, taxModel: 'exclude', categoryId: self::FIXTURE_CATEGORY_FASHION_ID);
        $this->seedFixtureOrderDetailTax(orderId: self::FIXTURE_TAX_INCLUDED_ORDER_ID, tax: 5, taxModel: 'include', categoryId: self::FIXTURE_CATEGORY_GADGETS_ID);
        $this->seedFixtureOrderDetailTax(orderId: self::FIXTURE_TAX_MIXED_WHOLESALE_ORDER_ID, tax: 12, taxModel: 'exclude', categoryId: self::FIXTURE_CATEGORY_FASHION_ID);
        $this->seedFixtureOrderDetailTax(orderId: self::FIXTURE_TAX_PREVIOUS_ORDER_ID, tax: 5, taxModel: 'exclude', categoryId: self::FIXTURE_CATEGORY_FASHION_ID);
        $this->seedFixtureOrderDetailTax(orderId: self::FIXTURE_TAX_OTHER_VENDOR_ORDER_ID, tax: 9, taxModel: 'exclude', categoryId: self::FIXTURE_CATEGORY_GADGETS_ID);
        $this->seedFixtureOrderDetailTax(orderId: self::FIXTURE_UNTAXED_ORDER_ID, tax: 0, taxModel: 'exclude', categoryId: self::FIXTURE_CATEGORY_GADGETS_ID);

        DB::table('order_details')->insert([
            'order_id' => self::FIXTURE_TAX_MIXED_WHOLESALE_ORDER_ID,
            'product_id' => self::FIXTURE_PRODUCT_ID,
            'seller_id' => self::FIXTURE_SELLER_ID,
            'qty' => 1,
            'price' => 100,
            'tax' => 8,
            'tax_model' => 'include',
            'discount' => 0,
            'delivery_status' => 'delivered',
            'payment_status' => 'paid',
            'product_details' => json_encode(['category_id' => self::FIXTURE_CATEGORY_GADGETS_ID]),
            'created_at' => self::FIXTURE_LATER_DATE,
            'updated_at' => self::FIXTURE_LATER_DATE,
        ]);

        foreach ([
            [self::FIXTURE_TAX_ADDED_ORDER_ID, 8, 5, self::FIXTURE_SELLER_ID, self::FIXTURE_CURRENT_DATE],
            [self::FIXTURE_TAX_INCLUDED_ORDER_ID, 10, 5, self::FIXTURE_SELLER_ID, self::FIXTURE_CURRENT_DATE],
            [self::FIXTURE_TAX_MIXED_WHOLESALE_ORDER_ID, 8, 12, self::FIXTURE_SELLER_ID, self::FIXTURE_CURRENT_DATE],
            [self::FIXTURE_TAX_MIXED_WHOLESALE_ORDER_ID, 10, 8, self::FIXTURE_SELLER_ID, self::FIXTURE_CURRENT_DATE],
            [self::FIXTURE_TAX_PREVIOUS_ORDER_ID, 8, 5, self::FIXTURE_SELLER_ID, self::FIXTURE_PREVIOUS_DATE],
            [self::FIXTURE_TAX_OTHER_VENDOR_ORDER_ID, 10, 9, self::FIXTURE_OTHER_SELLER_ID, self::FIXTURE_CURRENT_DATE],
        ] as [$orderId, $rate, $amount, $sellerId, $date]) {
            $this->seedFixtureOrderTaxRow(orderId: $orderId, amount: $amount, rate: $rate, sellerId: $sellerId, date: $date);
        }
    }

    private function seedFixtureOrderTaxRow(int $orderId, float $amount, float $rate = 5, int $sellerId = self::FIXTURE_SELLER_ID, string $date = self::FIXTURE_CURRENT_DATE, string $taxOn = 'basic'): void
    {
        DB::table('order_taxes')->insert([
            'tax_name' => 'VAT',
            'tax_type' => 'order_wise',
            'tax_on' => $taxOn,
            'tax_rate' => $rate,
            'tax_amount' => $amount,
            'order_id' => $orderId,
            'order_type' => 'order',
            'tax_id' => 1,
            'seller_id' => $sellerId,
            'seller_type' => 'vendor',
            'system_tax_setup_id' => 1,
            'tax_for' => 'tax_for_orders',
            'created_at' => $date,
            'updated_at' => $date,
        ]);
    }

    private function seedFixtureOrderDetailTax(int $orderId, float $tax, string $taxModel, int $categoryId): void
    {
        DB::table('order_details')->where('order_id', $orderId)->update([
            'tax' => $tax,
            'tax_model' => $taxModel,
            'product_details' => json_encode(['category_id' => $categoryId]),
        ]);
    }

    private function seedFixtureExpenseData(): void
    {
        $sellerCoupon = ['coupon_discount_bearer' => 'seller'];
        $orders = [
            self::FIXTURE_FIRST_ORDER_ID => [...$sellerCoupon, 'coupon_code' => 'URBAN10', 'discount_amount' => 12],
            self::FIXTURE_FIRST_ORDER_ID + 2 => ['extra_discount' => 10, 'extra_discount_type' => 'flat', 'is_shipping_free' => 0],
            self::FIXTURE_FIRST_ORDER_ID + 3 => ['extra_discount' => 4, 'is_shipping_free' => 1, 'free_delivery_bearer' => 'seller'],
            self::FIXTURE_FIRST_ORDER_ID + 4 => ['coupon_discount_bearer' => 'inhouse', 'coupon_code' => 'ADMIN5', 'discount_amount' => 7],
            self::FIXTURE_FIRST_ORDER_ID + 5 => ['extra_discount' => 6, 'is_shipping_free' => 1, 'free_delivery_bearer' => 'admin'],
            self::FIXTURE_FIRST_ORDER_ID + 6 => [...$sellerCoupon, 'coupon_code' => 'URBAN10', 'discount_amount' => 500],
            self::FIXTURE_FIRST_ORDER_ID + 9 => [...$sellerCoupon, 'coupon_code' => 'URBAN10', 'discount_amount' => 9],
            self::FIXTURE_FIRST_ORDER_ID + 11 => [...$sellerCoupon, 'coupon_code' => 'OTHER50', 'discount_amount' => 50],
        ];

        foreach ($orders as $orderId => $columns) {
            DB::table('orders')->where('id', $orderId)->update($columns);
        }

        foreach ([self::FIXTURE_FIRST_ORDER_ID => 3, self::FIXTURE_FIRST_ORDER_ID + 1 => 8, self::FIXTURE_FIRST_ORDER_ID + 9 => 2] as $orderId => $discount) {
            DB::table('order_details')->where('order_id', $orderId)->update(['discount' => $discount]);
        }

        DB::table('order_details')->insert([
            'order_id' => self::FIXTURE_FIRST_ORDER_ID + 1,
            'product_id' => self::FIXTURE_PRODUCT_ID,
            'seller_id' => self::FIXTURE_SELLER_ID,
            'qty' => 1,
            'price' => 100,
            'tax' => 0,
            'discount' => 99,
            'refund_request' => 2,
            'delivery_status' => 'delivered',
            'payment_status' => 'paid',
            'created_at' => self::FIXTURE_LATER_DATE,
            'updated_at' => self::FIXTURE_LATER_DATE,
        ]);
    }

    private function seedFixtureWithdrawals(): void
    {
        DB::table('withdrawal_methods')->insert([
            'id' => self::FIXTURE_WITHDRAWAL_METHOD_ID,
            'method_name' => 'Fixture bank transfer',
            'method_fields' => '[]',
            'created_at' => self::FIXTURE_PREVIOUS_DATE,
            'updated_at' => self::FIXTURE_PREVIOUS_DATE,
        ]);

        foreach ([
            ['id' => self::FIXTURE_PENDING_WITHDRAWAL_ID, 'seller_id' => self::FIXTURE_SELLER_ID, 'approved' => 0, 'amount' => 150, 'created_at' => self::FIXTURE_LATER_DATE, 'updated_at' => self::FIXTURE_LATER_DATE],
            ['id' => self::FIXTURE_APPROVED_WITHDRAWAL_ID, 'seller_id' => self::FIXTURE_SELLER_ID, 'approved' => 1, 'amount' => 300, 'created_at' => self::FIXTURE_CURRENT_DATE, 'updated_at' => self::FIXTURE_LATER_DATE, 'transaction_note' => 'Paid to bank'],
            ['id' => self::FIXTURE_DENIED_WITHDRAWAL_ID, 'seller_id' => self::FIXTURE_SELLER_ID, 'approved' => 2, 'amount' => 50, 'created_at' => self::FIXTURE_CURRENT_DATE, 'updated_at' => self::FIXTURE_CURRENT_DATE, 'transaction_note' => 'Account name does not match', 'withdrawal_method_id' => null],
            ['id' => self::FIXTURE_OLD_DENIED_WITHDRAWAL_ID, 'seller_id' => self::FIXTURE_SELLER_ID, 'approved' => 2, 'amount' => 70, 'created_at' => self::FIXTURE_PREVIOUS_DATE, 'updated_at' => self::FIXTURE_PREVIOUS_DATE],
            ['id' => self::FIXTURE_OLD_PENDING_WITHDRAWAL_ID, 'seller_id' => self::FIXTURE_SELLER_ID, 'approved' => 0, 'amount' => 20, 'created_at' => self::FIXTURE_PREVIOUS_DATE, 'updated_at' => self::FIXTURE_PREVIOUS_DATE],
            ['id' => self::FIXTURE_OTHER_VENDOR_WITHDRAWAL_ID, 'seller_id' => self::FIXTURE_OTHER_SELLER_ID, 'approved' => 0, 'amount' => 999, 'created_at' => self::FIXTURE_CURRENT_DATE, 'updated_at' => self::FIXTURE_CURRENT_DATE],
            ['id' => self::FIXTURE_DELIVERY_MAN_WITHDRAWAL_ID, 'seller_id' => self::FIXTURE_SELLER_ID, 'delivery_man_id' => 990, 'approved' => 0, 'amount' => 888, 'created_at' => self::FIXTURE_CURRENT_DATE, 'updated_at' => self::FIXTURE_CURRENT_DATE],
        ] as $withdrawal) {
            DB::table('withdraw_requests')->insert($withdrawal + [
                'delivery_man_id' => null,
                'withdrawal_method_id' => self::FIXTURE_WITHDRAWAL_METHOD_ID,
                'withdrawal_method_fields' => json_encode(['method_name' => 'Fixture bank transfer', 'account_number' => '1234564821']),
                'transaction_note' => null,
            ]);
        }
    }

    private function seedFixtureLedgerEntries(string $date, string $module, float $goods, float $commission, float $coupon): void
    {
        $this->seedFixtureLedgerLines(date: $date, module: $module, lines: [[LedgerTag::GOODS, 0, $goods], [LedgerTag::COMMISSION, $commission, 0], [LedgerTag::COUPON, $coupon, 0]]);
    }

    private function seedFixtureLedgerLines(string $date, string $module, array $lines): void
    {
        $key = 'report-fixture-'.Str::uuid();
        $journalId = DB::table('ledger_journals')->insertGetId([
            'number' => 'JV-REPORT-'.Str::upper(Str::random(12)),
            'event' => 'order_delivered',
            'idempotency_key' => $key,
            'payload_hash' => hash('sha256', $key),
            'source_type' => 'order',
            'source_id' => self::FIXTURE_FIRST_ORDER_ID,
            'occurred_at' => $date,
            'period' => Carbon::parse($date)->format('Y-m'),
            'segment' => $module,
            'currency' => 'USD',
            'origin' => 'live',
            'created_at' => $date,
        ]);
        $accountId = DB::table('ledger_accounts')->where('code', LedgerAccount::PAYABLE_TO_VENDORS)->value('id');
        $postedLines = array_values(array_filter($lines, fn (array $line): bool => (float) $line[1] != 0.0 || (float) $line[2] != 0.0));

        foreach ($postedLines as $lineNumber => [$tag, $debit, $credit]) {
            DB::table('ledger_entries')->insert([
                'journal_id' => $journalId,
                'line_no' => $lineNumber + 1,
                'account_id' => $accountId,
                'debit' => $debit,
                'credit' => $credit,
                'party_type' => LedgerAccount::PARTY_SELLER,
                'party_id' => (string) self::FIXTURE_SELLER_ID,
                'tag' => $tag,
                'segment' => $module,
                'occurred_at' => $date,
                'period' => Carbon::parse($date)->format('Y-m'),
                'origin' => 'live',
            ]);
        }
    }

    private function panelViewData(string $controllerClass, array $query = [], string $requestClass = FilterRequest::class): array
    {
        $request = $requestClass::create(url('/vendor/analytics/fixture'), 'GET', $query);
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->validateResolved();
        app()->instance('request', $request);

        /** @var View $view */
        $view = app($controllerClass)->index($request);

        return $view->getData();
    }
}

<?php

namespace Tests\Feature\Contract;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;

class VendorCouponCustomerAndClearanceCategoryTest extends ContractTestCase
{
    use SeedsMobileAuth;

    protected string $apiPrefix = 'api/v6';

    public function test_a_vendor_coupon_for_one_customer_names_that_customer(): void
    {
        $seller = $this->seedV6Vendor();
        $customerId = $this->seedCustomer(firstName: 'Rafi', lastName: 'Ahmed');
        $ownCode = $this->seedCoupon(addedBy: 'seller', sellerId: $seller['id'], customerId: $customerId);
        $adminCode = $this->seedCoupon(addedBy: 'admin', sellerId: $seller['id'], customerId: $customerId);

        $response = $this->apiGet('seller/coupons?limit=all', $this->bearer($seller['token']));

        $response->assertOk();
        $coupons = collect($response->json('content.data'))->keyBy('code');
        $this->assertSame(['id' => $customerId, 'f_name' => 'Rafi', 'l_name' => 'Ahmed'], $coupons[$ownCode]['customer']);
        $this->assertSame($customerId, $coupons[$adminCode]['customer_id']);
        $this->assertNull($coupons[$adminCode]['customer']);
    }

    public function test_a_clearance_sale_product_lists_its_category_and_brand(): void
    {
        $seller = $this->seedV6Vendor();
        $categoryId = DB::table('categories')->insertGetId([
            'name' => 'QA Bicycles',
            'slug' => 'qa-bicycles-'.uniqid(),
            'parent_id' => 0,
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $brandId = DB::table('brands')->insertGetId([
            'name' => 'QA Brand',
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $productId = $this->seedProduct(sellerId: $seller['id'], categoryId: $categoryId, brandId: $brandId);
        DB::table('stock_clearance_products')->insert([
            'added_by' => 'vendor',
            'product_id' => $productId,
            'user_id' => $seller['id'],
            'shop_id' => $seller['shop_id'],
            'is_active' => 1,
            'discount_type' => 'flat',
            'discount_amount' => 5,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->apiGet('seller/clearance-sale/products?limit=50', $this->bearer($seller['token']));

        $response->assertOk();
        $row = collect($response->json('content.data'))->firstWhere('product_id', $productId);
        $this->assertNotNull($row);
        $this->assertSame(['id' => $categoryId, 'name' => 'QA Bicycles'], $row['product']['category']);
        $this->assertSame(['id' => $brandId, 'name' => 'QA Brand'], $row['product']['brand']);
    }

    public function test_an_available_clearance_product_lists_its_category_and_brand(): void
    {
        $seller = $this->seedV6Vendor();
        $categoryId = DB::table('categories')->insertGetId([
            'name' => 'QA Digital Products',
            'slug' => 'qa-digital-products-'.uniqid(),
            'parent_id' => 0,
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $brandId = DB::table('brands')->insertGetId([
            'name' => 'QA Available Brand',
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $productId = $this->seedProduct(sellerId: $seller['id'], categoryId: $categoryId, brandId: $brandId);
        $productName = DB::table('products')->where('id', $productId)->value('name');

        $response = $this->apiGet('seller/clearance-sale/products/available?limit=20&offset=1&search='.urlencode($productName), $this->bearer($seller['token']));

        $response->assertOk();
        $row = collect($response->json('content.data'))->firstWhere('id', $productId);
        $this->assertNotNull($row);
        $this->assertSame(['id' => $categoryId, 'name' => 'QA Digital Products'], $row['category']);
        $this->assertSame(['id' => $brandId, 'name' => 'QA Available Brand'], $row['brand']);
    }

    private function seedV6Vendor(): array
    {
        return $this->seedApiSeller(['auth_token' => 'qacouponclearance'.str_pad((string) random_int(1, 999999), 20, '0', STR_PAD_LEFT)]);
    }

    private function seedCustomer(string $firstName, string $lastName): int
    {
        return DB::table('users')->insertGetId([
            'name' => "{$firstName} {$lastName}",
            'f_name' => $firstName,
            'l_name' => $lastName,
            'email' => 'qa.coupon.customer.'.uniqid().'@example.test',
            'password' => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seedCoupon(string $addedBy, int $sellerId, int $customerId): string
    {
        $code = strtoupper('QA'.substr(uniqid(), -8));
        DB::table('coupons')->insert([
            'added_by' => $addedBy,
            'business_module' => 'retail',
            'coupon_type' => 'discount_on_purchase',
            'coupon_bearer' => $addedBy === 'admin' ? 'inhouse' : 'seller',
            'seller_id' => $sellerId,
            'customer_id' => $customerId,
            'title' => 'QA coupon',
            'code' => $code,
            'start_date' => now()->subDay()->toDateString(),
            'expire_date' => now()->addMonth()->toDateString(),
            'min_purchase' => 100,
            'max_discount' => 10,
            'discount' => 10,
            'discount_type' => 'amount',
            'status' => 1,
            'limit' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $code;
    }

    private function seedProduct(int $sellerId, int $categoryId, int $brandId): int
    {
        $productId = DB::table('products')->insertGetId([
            'name' => 'QA Clearance Product',
            'slug' => 'qa-clearance-product-'.uniqid(),
            'added_by' => 'seller',
            'user_id' => $sellerId,
            'product_type' => 'physical',
            'category_id' => $categoryId,
            'brand_id' => $brandId,
            'category_ids' => json_encode([['id' => (string) $categoryId, 'position' => 1]]),
            'unit_price' => 100,
            'current_stock' => 10,
            'choice_options' => json_encode([]),
            'discount' => 0,
            'discount_type' => 'flat',
            'tax' => 0,
            'tax_type' => 'percent',
            'tax_model' => 'exclude',
            'status' => 1,
            'request_status' => 1,
            'thumbnail' => 'def.png',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('products_retail')->insert([
            'product_id' => $productId,
            'purchase_price' => 0,
            'variation' => json_encode([]),
            'color_image' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $productId;
    }
}

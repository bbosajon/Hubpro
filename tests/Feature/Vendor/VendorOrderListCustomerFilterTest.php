<?php

namespace Tests\Feature\Vendor;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Seller;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorOrderListCustomerFilterTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_order_list_renders_an_ajax_customer_filter_instead_of_every_customer(): void
    {
        $seller = $this->seller();
        $buyerMarker = 'Buy'.Str::lower(Str::random(8));
        $bystanderMarker = 'Bys'.Str::lower(Str::random(8));
        $this->order(sellerId: $seller->id, sellerIs: 'seller', customerId: $this->customer(firstName: $buyerMarker)->id);
        $this->customer(firstName: $bystanderMarker);

        $response = $this->actingAs($seller, 'seller')
            ->get(route('vendor.retail.orders.list', ['status' => 'all']))
            ->assertOk()
            ->assertViewMissing('customers');

        $html = $response->getContent();
        $this->assertStringContainsString('data-ajax-url="'.route('vendor.retail.orders.customers').'"', $html);
        $this->assertStringNotContainsString($bystanderMarker, $html);
        $this->assertNull($response->viewData('selectedCustomer'));
    }

    public function test_selected_customer_is_preloaded_only_when_they_ordered_from_the_vendor(): void
    {
        $seller = $this->seller();
        $buyerMarker = 'Sel'.Str::lower(Str::random(8));
        $strangerMarker = 'Str'.Str::lower(Str::random(8));
        $buyer = $this->customer(firstName: $buyerMarker);
        $stranger = $this->customer(firstName: $strangerMarker);
        $this->order(sellerId: $seller->id, sellerIs: 'seller', customerId: $buyer->id);
        $this->order(sellerId: $this->seller()->id, sellerIs: 'seller', customerId: $stranger->id);

        $buyerResponse = $this->actingAs($seller, 'seller')
            ->get(route('vendor.retail.orders.list', ['status' => 'all', 'customer_id' => $buyer->id]))
            ->assertOk();
        $this->assertSame(['id' => $buyer->id, 'text' => trim($buyer->f_name.' '.$buyer->l_name).' ('.$buyer->phone.')'], $buyerResponse->viewData('selectedCustomer'));
        $this->assertStringContainsString($buyerMarker, $buyerResponse->getContent());

        $strangerResponse = $this->actingAs($seller, 'seller')
            ->get(route('vendor.retail.orders.list', ['status' => 'all', 'customer_id' => $stranger->id]))
            ->assertOk();
        $this->assertNull($strangerResponse->viewData('selectedCustomer'));
        $this->assertStringNotContainsString($strangerMarker, $strangerResponse->getContent());
    }

    public function test_customer_lookup_offers_only_customers_who_ordered_from_the_vendor(): void
    {
        $seller = $this->seller();
        $marker = 'Lk'.Str::lower(Str::random(8));
        $buyer = $this->customer(firstName: $marker.'a');
        $otherVendorsBuyer = $this->customer(firstName: $marker.'b');
        $inHouseBuyer = $this->customer(firstName: $marker.'c');
        $this->customer(firstName: $marker.'d');
        $this->order(sellerId: $seller->id, sellerIs: 'seller', customerId: $buyer->id);
        $this->order(sellerId: $this->seller()->id, sellerIs: 'seller', customerId: $otherVendorsBuyer->id);
        $this->order(sellerId: $seller->id, sellerIs: 'admin', customerId: $inHouseBuyer->id);

        $options = $this->actingAs($seller, 'seller')
            ->getJson(route('vendor.retail.orders.customers', ['searchValue' => $marker]))
            ->assertOk()
            ->json();

        $this->assertSame(['all', $buyer->id], array_column($options, 'id'));
    }

    public function test_opening_the_list_marks_only_this_vendors_orders_as_checked(): void
    {
        $seller = $this->seller();
        $customerId = $this->customer(firstName: 'Chk'.Str::random(6))->id;
        $vendorOrderId = $this->order(sellerId: $seller->id, sellerIs: 'seller', customerId: $customerId);
        $adminOrderId = $this->order(sellerId: $seller->id, sellerIs: 'admin', customerId: $customerId);

        $this->actingAs($seller, 'seller')
            ->get(route('vendor.retail.orders.list', ['status' => 'all']))
            ->assertOk();

        $this->assertSame(1, (int) DB::table('orders')->where('id', $vendorOrderId)->value('checked'));
        $this->assertSame(0, (int) DB::table('orders')->where('id', $adminOrderId)->value('checked'));
    }

    public function test_marking_orders_checked_leaves_their_last_update_time_alone(): void
    {
        $seller = $this->seller();
        $customerId = $this->customer(firstName: 'Chk'.Str::random(6))->id;
        $orderIds = [
            $this->order(sellerId: $seller->id, sellerIs: 'seller', customerId: $customerId),
            $this->order(sellerId: $seller->id, sellerIs: 'seller', customerId: $customerId),
        ];
        $updatedAt = now()->subDays(3)->startOfSecond();
        DB::table('orders')->whereIn('id', $orderIds)->update(['updated_at' => $updatedAt]);

        $this->actingAs($seller, 'seller')
            ->get(route('vendor.retail.orders.list', ['status' => 'all']))
            ->assertOk();

        foreach ($orderIds as $orderId) {
            $order = DB::table('orders')->where('id', $orderId)->first(['checked', 'updated_at']);
            $this->assertSame(1, (int) $order->checked);
            $this->assertSame($updatedAt->toDateTimeString(), (string) $order->updated_at);
        }
    }

    public function test_guest_cannot_use_the_vendor_order_customer_lookup(): void
    {
        $this->getJson(route('vendor.retail.orders.customers'))->assertRedirect();
    }

    private function order(int $sellerId, string $sellerIs, int $customerId): int
    {
        return DB::table('orders')->insertGetId([
            'customer_id' => $customerId,
            'is_guest' => 0,
            'seller_id' => $sellerId,
            'seller_is' => $sellerIs,
            'order_status' => 'pending',
            'payment_status' => 'unpaid',
            'order_type' => 'default_type',
            'business_module' => 'retail',
            'order_amount' => 100,
            'checked' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function seller(): Seller
    {
        return Seller::query()->create([
            'f_name' => 'Order',
            'l_name' => 'Vendor',
            'phone' => '0190000'.random_int(1000, 9999),
            'email' => 'order-list-vendor-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
            'status' => 'approved',
        ]);
    }

    private function customer(string $firstName): User
    {
        return User::query()->create([
            'f_name' => $firstName,
            'l_name' => 'Buyer',
            'phone' => '0180'.random_int(1000000, 9999999),
            'email' => 'order-list-customer-'.Str::lower(Str::random(10)).'@example.com',
            'password' => bcrypt('12345678'),
        ]);
    }
}

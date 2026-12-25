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

class VendorCustomerOptionSearchTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const OPTION_LIMIT = 20;

    private ?Seller $seller = null;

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

    public function test_search_returns_only_matching_customers_as_id_and_text(): void
    {
        $marker = 'Zq'.Str::lower(Str::random(8));
        $match = $this->customer(firstName: $marker);
        $this->customer(firstName: 'Other'.Str::random(6));

        $options = $this->searchOptions(['searchValue' => $marker]);

        $this->assertCount(1, $options);
        $this->assertSame($match->id, $options[0]['id']);
        $this->assertSame($marker.' Buyer ('.$match->phone.')', $options[0]['text']);
    }

    public function test_a_customer_with_no_order_from_the_seller_is_not_returned(): void
    {
        $marker = 'No'.Str::lower(Str::random(8));
        $this->customer(firstName: $marker, ordersFromSeller: false);

        $this->assertSame([], $this->searchOptions(['searchValue' => $marker]));
    }

    public function test_a_customer_with_no_order_is_returned_on_an_exact_phone_match(): void
    {
        $marker = 'Ph'.Str::lower(Str::random(8));
        $customer = $this->customer(firstName: $marker, ordersFromSeller: false);

        $options = $this->searchOptions(['searchValue' => $customer->phone]);

        $this->assertSame([$customer->id], array_column($options, 'id'));
    }

    public function test_customer_without_a_first_name_still_gets_a_label(): void
    {
        $marker = 'Nf'.Str::lower(Str::random(8));
        $customer = $this->customer(firstName: null, lastName: $marker);

        $options = $this->searchOptions(['searchValue' => $marker]);

        $this->assertCount(1, $options);
        $this->assertSame($marker.' ('.$customer->phone.')', $options[0]['text']);
        $this->searchOptions([]);
    }

    public function test_demo_mode_masks_the_phone_in_the_label(): void
    {
        config(['app.mode' => 'demo']);
        $marker = 'Dm'.Str::lower(Str::random(8));
        $customer = $this->customer(firstName: $marker);

        $options = $this->searchOptions(['searchValue' => $marker]);

        $this->assertSame($marker.' Buyer ('.substr($customer->getRawOriginal('phone'), 0, 2).'****)', $options[0]['text']);
    }

    public function test_search_is_capped_at_twenty_rows_and_never_offers_the_walk_in_customer(): void
    {
        $marker = 'Cap'.Str::lower(Str::random(8));
        foreach (range(1, self::OPTION_LIMIT + 5) as $index) {
            $this->customer(firstName: $marker.$index);
        }

        $options = $this->searchOptions(['searchValue' => $marker]);
        $this->assertCount(self::OPTION_LIMIT, $options);

        $unfiltered = $this->searchOptions([]);
        $this->assertLessThanOrEqual(self::OPTION_LIMIT, count($unfiltered));
        $this->assertNotContains(0, array_column($unfiltered, 'id'));
    }

    public function test_pos_page_does_not_render_the_customer_list(): void
    {
        $marker = 'Pos'.Str::lower(Str::random(8));
        $this->customer(firstName: $marker);

        $html = $this->actingAs($this->seller(), 'seller')
            ->get(route('vendor.retail.pos.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString($marker, $html);
        $this->assertStringContainsString(route('vendor.retail.pos.customer-search'), $html);
    }

    public function test_selected_customer_is_the_only_preloaded_option_and_keeps_its_id_for_order_placement(): void
    {
        $marker = 'Sel'.Str::lower(Str::random(8));
        $selected = $this->customer(firstName: $marker);
        $this->customer(firstName: 'Bystander'.Str::random(6));

        $html = $this->actingAs($this->seller(), 'seller')
            ->withSession(['current_user' => 'saved-customer-'.$selected->id])
            ->get(route('vendor.retail.pos.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString($marker.' Buyer', $html);
        $this->assertStringContainsString('data-id="'.$selected->id.'"', $html);
        $this->assertStringContainsString('name="customer_id" id="customer_id" value="'.$selected->id.'"', $html);
        $this->assertStringNotContainsString('Bystander', $html);
    }

    public function test_guest_cannot_use_the_vendor_customer_search(): void
    {
        $this->getJson(route('vendor.retail.pos.customer-search'))->assertRedirect();
    }

    private function searchOptions(array $query): array
    {
        return $this->actingAs($this->seller(), 'seller')
            ->getJson(route('vendor.retail.pos.customer-search', $query))
            ->assertOk()
            ->json();
    }

    private function seller(): Seller
    {
        return $this->seller ??= Seller::query()->create([
            'f_name' => 'Option',
            'l_name' => 'Vendor',
            'phone' => '0190000'.random_int(1000, 9999),
            'email' => 'option-vendor-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
            'status' => 'approved',
            'pos_status' => 1,
        ]);
    }

    private function customer(?string $firstName, string $lastName = 'Buyer', bool $ordersFromSeller = true): User
    {
        $customer = User::query()->create([
            'f_name' => $firstName,
            'l_name' => $lastName,
            'phone' => '0180'.random_int(1000000, 9999999),
            'email' => 'option-customer-'.Str::lower(Str::random(10)).'@example.com',
            'password' => bcrypt('12345678'),
        ]);

        if ($ordersFromSeller) {
            DB::table('orders')->insert([
                'customer_id' => $customer->id, 'is_guest' => 0, 'seller_id' => $this->seller()->id, 'seller_is' => 'seller',
                'order_status' => 'delivered', 'payment_status' => 'paid', 'order_type' => 'default_type',
                'order_amount' => 10, 'discount_amount' => 0, 'extra_discount' => 0, 'is_shipping_free' => 0,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $customer;
    }
}

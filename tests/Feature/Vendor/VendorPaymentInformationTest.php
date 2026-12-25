<?php

namespace Tests\Feature\Vendor;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Seller;
use App\Models\VendorWithdrawMethodInfo;
use App\Models\WithdrawalMethod;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorPaymentInformationTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    public function test_the_edit_form_posts_an_inactive_status_when_the_toggle_is_off(): void
    {
        $seller = $this->seller();
        $method = $this->paymentInformation(seller: $seller, isDefault: false);

        $this->withSession(['local' => 'en'])->actingAs($seller, 'seller')
            ->get(route('vendor.shop.payment-information.index'))
            ->assertOk()
            ->assertSee('<input type="hidden" value="0" name="status">', false);

        $this->actingAs($seller, 'seller')
            ->post(route('vendor.shop.payment-information.update'), [
                'id' => $method->id,
                'method_name' => $method->method_name,
                'withdraw_method_id' => $method->withdraw_method_id,
                'status' => '0',
            ])
            ->assertOk()
            ->assertJson(['status' => true]);

        $this->assertFalse((bool) $method->refresh()->is_active);
    }

    public function test_an_empty_search_result_does_not_offer_to_add_payment_information(): void
    {
        $seller = $this->seller();
        $this->paymentInformation(seller: $seller, isDefault: true);

        $this->withSession(['local' => 'en'])->actingAs($seller, 'seller')
            ->get(route('vendor.shop.payment-information.index', ['search' => 'zz'.Str::random(12)]))
            ->assertOk()
            ->assertViewHas('isSearching', true)
            ->assertSee('No data found')
            ->assertDontSee('No payment information added yet');

        $this->withSession(['local' => 'en'])->actingAs($this->seller(excludeId: $seller->id), 'seller')
            ->get(route('vendor.shop.payment-information.index'))
            ->assertOk()
            ->assertViewHas('isSearching', false);
    }

    private function seller(?int $excludeId = null): Seller
    {
        return $this->requireFixture(
            Seller::query()->where('status', 'approved')->whereHas('shops')
                ->when($excludeId !== null, fn ($query) => $query->where('id', '!=', $excludeId))
                ->orderBy('id')->first(),
            'approved seller with a shop',
        );
    }

    private function paymentInformation(Seller $seller, bool $isDefault): VendorWithdrawMethodInfo
    {
        $withdrawalMethod = WithdrawalMethod::query()->create([
            'method_name' => 'Payout '.Str::random(8),
            'method_fields' => [],
            'is_default' => 0,
            'is_active' => 1,
            'vendor_status' => 1,
            'customer_status' => 0,
        ]);

        return VendorWithdrawMethodInfo::query()->create([
            'user_id' => $seller->id,
            'withdraw_method_id' => $withdrawalMethod->id,
            'method_name' => 'Account '.Str::random(8),
            'method_info' => [],
            'is_active' => 1,
            'is_default' => $isDefault,
        ]);
    }
}

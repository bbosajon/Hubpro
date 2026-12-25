<?php

namespace Tests\Feature\Pos;

use App\Enums\SessionKey;
use App\Models\Admin;
use App\Models\Seller;
use App\Services\New\BusinessSettingService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Pos\Support\PosFixtureTrait;
use Tests\TestCase;

class QuickViewMissingProductTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PosFixtureTrait;

    private const MISSING_PRODUCT = 999999999;

    private const ADMIN_PRODUCT = 1;

    private const VENDOR = 1;

    private const VENDOR_PRODUCT = 6;

    private const OTHER_VENDOR_PRODUCT = 46;

    private const WALK_IN_CART = 'walk-in-customer-qvmissing01';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();

        $this->useEnglishPosSession();
        $this->pinSimpleProduct(productId: self::ADMIN_PRODUCT, unitPrice: 20);
        $this->withSession([
            SessionKey::CURRENT_USER => self::WALK_IN_CART,
            SessionKey::CART_NAME => [self::WALK_IN_CART],
        ]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_admin_quick_view_of_an_unknown_product_answers_not_found_instead_of_crashing(): void
    {
        $this->actingAs(Admin::query()->findOrFail(1), 'admin');

        $this->getJson(route('admin.retail.pos.quick-view', ['product_id' => self::MISSING_PRODUCT]))
            ->assertStatus(422)
            ->assertJsonPath('errors.0.error_code', 'product_id')
            ->assertJsonPath('errors.0.message', 'Selected product could not be found');
    }

    public function test_admin_quick_view_of_a_wholesale_product_answers_not_found(): void
    {
        $this->actingAs(Admin::query()->findOrFail(1), 'admin');
        $wholesaleProductId = $this->requireFixture(DB::table('products')->where('business_module', 'wholesale')->value('id'), 'wholesale product');

        $this->getJson(route('admin.retail.pos.quick-view', ['product_id' => $wholesaleProductId]))
            ->assertStatus(422)
            ->assertJsonPath('errors.0.message', 'Selected product could not be found');
    }

    public function test_admin_quick_view_of_a_retail_product_still_renders(): void
    {
        $this->actingAs(Admin::query()->findOrFail(1), 'admin');

        $this->getJson(route('admin.retail.pos.quick-view', ['product_id' => self::ADMIN_PRODUCT]))
            ->assertOk()
            ->assertJsonPath('success', 1);
    }

    public function test_admin_variant_price_of_an_unknown_product_answers_not_found_instead_of_crashing(): void
    {
        $this->actingAs(Admin::query()->findOrFail(1), 'admin');

        $this->postJson(route('admin.retail.pos.get-variant-price'), ['id' => self::MISSING_PRODUCT, 'quantity' => 1])
            ->assertStatus(422)
            ->assertJsonPath('errors.0.error_code', 'id')
            ->assertJsonPath('errors.0.message', 'Selected product could not be found');
    }

    public function test_vendor_quick_view_of_an_unknown_product_answers_not_found_instead_of_crashing(): void
    {
        $this->actingAsPosVendor();

        $this->getJson(route('vendor.retail.pos.quick-view', ['product_id' => self::MISSING_PRODUCT]))->assertNotFound();
    }

    public function test_vendor_quick_view_of_another_vendors_product_answers_not_found(): void
    {
        $this->actingAsPosVendor();
        $this->requireFixture(DB::table('products')->where('id', self::OTHER_VENDOR_PRODUCT)->where('added_by', 'seller')->where('user_id', '!=', self::VENDOR)->value('id'), 'product of another vendor');

        $this->getJson(route('vendor.retail.pos.quick-view', ['product_id' => self::OTHER_VENDOR_PRODUCT]))->assertNotFound();
    }

    public function test_vendor_quick_view_of_their_own_product_still_renders(): void
    {
        $this->actingAsPosVendor();
        $this->requireFixture(DB::table('products')->where('id', self::VENDOR_PRODUCT)->where('added_by', 'seller')->where('user_id', self::VENDOR)->where('business_module', 'retail')->value('id'), 'retail product of the vendor');

        $this->getJson(route('vendor.retail.pos.quick-view', ['product_id' => self::VENDOR_PRODUCT]))
            ->assertOk()
            ->assertJsonPath('success', 1);
    }

    private function actingAsPosVendor(): void
    {
        DB::table('sellers')->where('id', self::VENDOR)->update(['pos_status' => 1]);
        app(BusinessSettingService::class)->updateOrInsert(params: ['type' => 'seller_pos'], data: ['value' => 1]);
        $this->actingAs(Seller::query()->findOrFail(self::VENDOR), 'seller');
    }
}

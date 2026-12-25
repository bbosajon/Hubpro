<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\ActivationCheckMiddleware;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Jobs\GenerateSiteMapJob;
use App\Models\Admin;
use App\Models\Seller;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class StateChangingVerbTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const FULL_ACCESS_ID = 900931;

    private const FORBIDDEN_SUFFIXES = ['delete', 'destroy', 'logout', 'remove', 'remove-all', 'update-status', 'status', 'close'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->withoutMiddleware([ActivationCheckMiddleware::class, CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    public static function movedRoutes(): array
    {
        return [
            'vendor withdraw close' => ['vendor.business-settings.withdraw.close', ['id' => 1], 'POST'],
            'admin logout' => ['admin.logout', [], 'POST'],
            'vendor logout' => ['vendor.auth.logout', [], 'POST'],
            'admin language delete' => ['admin.settings.system-setup.language.delete', ['lang' => 'xx'], 'DELETE'],
            'admin delete page' => ['admin.settings.seo-settings.robots-meta-content.delete-page', [], 'DELETE'],
            'admin sitemap delete' => ['admin.settings.seo-settings.sitemap-delete', [], 'DELETE'],
            'admin sitemap generate' => ['admin.settings.seo-settings.sitemap-generate', [], 'POST'],
            'admin sitemap generate and upload' => ['admin.settings.seo-settings.sitemap-generate-upload', [], 'POST'],
            'admin language auto translate' => ['admin.settings.system-setup.language.auto-translate', ['lang' => 'xx'], 'POST'],
            'admin retail coupon status' => ['admin.retail.coupon.status', ['id' => 1, 'status' => 1], 'POST'],
            'admin wholesale coupon status' => ['admin.wholesale.coupon.status', ['id' => 1, 'status' => 1], 'POST'],
            'admin blog category status' => ['admin.settings.content.blog.category.status-update', [], 'POST'],
            'vendor retail coupon status' => ['vendor.retail.coupon.update-status', ['id' => 1, 'status' => 1], 'POST'],
            'vendor wholesale coupon status' => ['vendor.wholesale.coupon.update-status', ['id' => 1, 'status' => 1], 'POST'],
            'vendor payment information delete' => ['vendor.shop.payment-information.delete', ['id' => 1], 'DELETE'],
            'vendor auction delete image' => ['vendor.auction.products.delete-image', ['id' => 1, 'name' => 'a.png'], 'DELETE'],
            'admin auction delete image' => ['admin.auction.products.delete-image', ['id' => 1, 'name' => 'a.png'], 'DELETE'],
            'vendor pos cancel held order' => ['vendor.retail.pos.cancel-order', [], 'POST'],
            'customer order cancel' => ['order-cancel', ['id' => 1], 'POST'],
            'admin vat tax update' => ['admin.settings.vat-tax.update', [], 'POST'],
        ];
    }

    #[Test]
    #[DataProvider('movedRoutes')]
    public function the_old_get_url_is_refused_and_the_route_only_accepts_the_new_verb(string $name, array $parameters, string $verb): void
    {
        $route = Route::getRoutes()->getByName($name);
        $this->assertNotNull($route, $name);
        $this->assertContains($verb, $route->methods());
        $this->assertNotContains('GET', $route->methods());

        $this->get(route($name, $parameters))->assertStatus(405);
    }

    #[Test]
    public function an_admin_logs_out_with_post_only(): void
    {
        $admin = $this->fullAccessAdmin();

        $this->actingAs($admin, 'admin')->get(route('admin.logout'))->assertStatus(405);
        $this->assertAuthenticatedAs($admin, 'admin');

        $this->actingAs($admin, 'admin')->post(route('admin.logout'))->assertRedirect();
        $this->assertGuest('admin');
    }

    #[Test]
    public function a_vendor_cannot_log_out_with_get(): void
    {
        $seller = $this->seller();

        $this->actingAs($seller, 'seller')->get(route('vendor.auth.logout'))->assertStatus(405);
        $this->assertAuthenticatedAs($seller, 'seller');
    }

    #[Test]
    public function a_vendor_with_a_remember_token_logs_out_with_post(): void
    {
        $seller = $this->seller();
        $seller->forceFill(['remember_token' => 'remember-token-before'])->saveQuietly();

        $this->actingAs($seller, 'seller')
            ->post(route('vendor.auth.logout'))
            ->assertRedirect(route('vendor.auth.login'));

        $this->assertGuest('seller');
    }

    #[Test]
    public function a_vendor_closes_a_pending_withdraw_with_post_only(): void
    {
        $seller = $this->seller();
        DB::table('seller_wallets')->updateOrInsert(['seller_id' => $seller->id], ['pending_withdraw' => 50]);
        $pendingBefore = (float) DB::table('seller_wallets')->where('seller_id', $seller->id)->value('pending_withdraw');
        $withdrawId = DB::table('withdraw_requests')->insertGetId([
            'seller_id' => $seller->id,
            'amount' => 20,
            'approved' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $url = route('vendor.business-settings.withdraw.close', ['id' => $withdrawId]);

        $this->actingAs($seller, 'seller')->get($url)->assertStatus(405);
        $this->assertDatabaseHas('withdraw_requests', ['id' => $withdrawId]);

        $this->actingAs($seller, 'seller')->post($url)->assertRedirect();
        $this->assertDatabaseMissing('withdraw_requests', ['id' => $withdrawId]);
        $this->assertEquals($pendingBefore - 20, (float) DB::table('seller_wallets')->where('seller_id', $seller->id)->value('pending_withdraw'));
    }

    #[Test]
    public function the_header_clear_cart_forms_post_with_a_csrf_token_in_both_themes(): void
    {
        $headerModuleCarts = [
            ['label' => 'Retail', 'item_count' => 2, 'total_amount' => 10, 'total_amount_label' => '10', 'view_url' => '/shop-cart', 'clear_url' => route('cart.remove-all'), 'is_clear_post' => true],
            ['label' => 'Wholesale', 'item_count' => 1, 'total_amount' => 5, 'total_amount_label' => '5', 'view_url' => '/wholesale', 'clear_url' => route('wholesale.cart.clear'), 'is_clear_post' => true],
        ];

        foreach ([
            resource_path('themes/default/layouts/front-end/partials/_module-cart-panel.blade.php'),
            resource_path('themes/theme_aster/theme-views/layouts/partials/_module-cart-panel.blade.php'),
        ] as $panel) {
            $html = view()->file($panel, ['headerModuleCarts' => $headerModuleCarts])->render();

            $this->assertSame(2, substr_count($html, 'method="post"'), $panel);
            $this->assertSame(2, substr_count($html, 'name="_token"'), $panel);
            $this->assertStringNotContainsString('method="get"', $html, $panel);
        }
    }

    #[Test]
    public function the_header_composer_marks_every_clear_cart_form_as_post(): void
    {
        $source = file_get_contents(base_path('Modules/Wholesale/app/View/Composers/Web/CartComposer.php'));

        $this->assertStringNotContainsString('isClearPost: false', $source);
    }

    #[Test]
    public function a_vendor_toggles_its_coupon_with_post_and_get_changes_nothing(): void
    {
        $coupon = $this->requireFixture(
            DB::table('coupons')->where('added_by', 'seller')->first(),
            'vendor coupon',
        );
        $seller = Seller::query()->findOrFail($coupon->seller_id);
        $flipped = $coupon->status ? 0 : 1;

        $this->actingAs($seller, 'seller')
            ->get(route('vendor.retail.coupon.update-status', ['id' => $coupon->id, 'status' => $flipped]))
            ->assertStatus(405);
        $this->assertSame((int) $coupon->status, (int) DB::table('coupons')->where('id', $coupon->id)->value('status'));

        $this->actingAs($seller, 'seller')
            ->post(route('vendor.retail.coupon.update-status', ['id' => $coupon->id, 'status' => $flipped]))
            ->assertOk();
        $this->assertSame($flipped, (int) DB::table('coupons')->where('id', $coupon->id)->value('status'));
    }

    public static function adminCouponStatusRoutes(): array
    {
        return [
            'retail' => ['admin.retail.coupon.status', 'retail'],
            'wholesale' => ['admin.wholesale.coupon.status', 'wholesale'],
        ];
    }

    #[Test]
    #[DataProvider('adminCouponStatusRoutes')]
    public function an_admin_toggles_a_coupon_with_post_and_get_changes_nothing(string $routeName, string $module): void
    {
        $coupon = $this->requireFixture(DB::table('coupons')->where('business_module', $module)->first(), $module.' coupon');
        $admin = $this->fullAccessAdmin();
        $flipped = $coupon->status ? 0 : 1;
        $url = route($routeName, ['id' => $coupon->id, 'status' => $flipped]);

        $this->actingAs($admin, 'admin')->get($url)->assertStatus(405);
        $this->assertSame((int) $coupon->status, (int) DB::table('coupons')->where('id', $coupon->id)->value('status'));

        $this->actingAs($admin, 'admin')
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->postJson($url, ['status' => $flipped])
            ->assertOk();
        $this->assertSame($flipped, (int) DB::table('coupons')->where('id', $coupon->id)->value('status'));
    }

    #[Test]
    public function an_admin_deletes_a_sitemap_with_delete_only(): void
    {
        $admin = $this->fullAccessAdmin();
        $url = route('admin.settings.seo-settings.sitemap-delete', ['path' => base64_encode('missing-sitemap.xml')]);

        $this->actingAs($admin, 'admin')->get($url)->assertStatus(405);
        $this->actingAs($admin, 'admin')->delete($url)->assertRedirect(route('admin.settings.seo-settings.sitemap'));
    }

    #[Test]
    public function an_admin_generates_a_sitemap_with_post_only(): void
    {
        Queue::fake();
        $admin = $this->fullAccessAdmin();

        foreach (['admin.settings.seo-settings.sitemap-generate', 'admin.settings.seo-settings.sitemap-generate-upload'] as $name) {
            $this->actingAs($admin, 'admin')->get(route($name))->assertStatus(405);
        }

        Queue::assertNothingPushed();

        $this->actingAs($admin, 'admin')->post(route('admin.settings.seo-settings.sitemap-generate'))->assertRedirect(route('admin.settings.seo-settings.sitemap'));

        Queue::assertPushed(GenerateSiteMapJob::class, 1);
    }

    #[Test]
    public function no_get_route_name_ends_in_a_state_changing_word(): void
    {
        $offenders = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $name = (string) $route->getName();

            if ($name === '' || ! in_array('GET', $route->methods(), true)) {
                continue;
            }

            foreach (self::FORBIDDEN_SUFFIXES as $suffix) {
                if ($name === $suffix || str_ends_with($name, '.'.$suffix)) {
                    $offenders[] = $name;
                    break;
                }
            }
        }

        $unexpected = array_values(array_unique($offenders));

        $this->assertSame([], $unexpected, 'GET routes that change state: '.implode(', ', $unexpected));
    }

    private function fullAccessAdmin(): Admin
    {
        DB::table('admins')->updateOrInsert(
            ['id' => self::FULL_ACCESS_ID],
            [
                'name' => 'Verb test super admin',
                'email' => 'verb-test-super@example.test',
                'password' => bcrypt('verb-test-super'),
                'admin_role_id' => 1,
                'status' => 1,
            ]
        );

        return Admin::query()->findOrFail(self::FULL_ACCESS_ID);
    }

    private function seller(): Seller
    {
        return $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', 1)->orderBy('id')->first(),
            'approved vendor',
        );
    }
}

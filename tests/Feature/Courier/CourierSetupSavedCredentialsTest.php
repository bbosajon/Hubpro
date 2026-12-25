<?php

namespace Tests\Feature\Courier;

use App\Enums\BusinessModule;
use App\Enums\DeliveryPartnerSetting;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Seller;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Courier\app\Models\CourierProviderSetting;
use Modules\Courier\app\ValueObjects\CourierOwner;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CourierSetupSavedCredentialsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PROVIDER = 'pathao_nepal';

    private const IN_HOUSE_SELLER_ID = 1;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/courier-setup-credential-views';

    private const STUB_LAYOUTS = ['layouts/admin/app', 'layouts/vendor/app'];

    private string $secret;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! addon_published_status('Courier')) {
            $this->markTestSkipped('Courier addon is not published.');
        }

        $this->secret = 'saved-secret-'.Str::random(24);

        Cache::flush();
        RequestMemo::flush();
        config(['app.mode' => 'live']);
        $this->stubPanelLayouts();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        foreach (self::STUB_LAYOUTS as $layout) {
            if (is_file(self::STUB_VIEW_ROOT.'/'.$layout.'.blade.php')) {
                unlink(self::STUB_VIEW_ROOT.'/'.$layout.'.blade.php');
            }
        }

        parent::tearDown();
    }

    public static function businessModules(): array
    {
        return [
            'retail' => [BusinessModule::RETAIL],
            'wholesale' => [BusinessModule::WHOLESALE],
        ];
    }

    #[DataProvider('businessModules')]
    public function test_the_admin_setup_screen_shows_the_saved_credentials(string $businessModule): void
    {
        $this->storeCredentials(owner: CourierOwner::platform($businessModule));

        $this->openAdminSetup(businessModule: $businessModule)
            ->assertOk()
            ->assertSee('value="'.$this->secret.'"', false)
            ->assertSee('value="client-id-visible"', false)
            ->assertDontSee(translate('Saved — leave blank to keep'));
    }

    #[DataProvider('businessModules')]
    public function test_the_vendor_setup_screen_shows_the_saved_credentials(string $businessModule): void
    {
        $seller = $this->approvedSeller();
        $this->storeCredentials(owner: CourierOwner::vendor($seller->id, $businessModule));

        $this->openVendorSetup(seller: $seller, businessModule: $businessModule)
            ->assertOk()
            ->assertSee('value="'.$this->secret.'"', false)
            ->assertSee('value="client-id-visible"', false);
    }

    public function test_demo_mode_shows_no_saved_credential_on_either_panel(): void
    {
        config(['app.mode' => 'demo']);
        $seller = $this->approvedSeller();
        $this->storeCredentials(owner: CourierOwner::platform(BusinessModule::RETAIL));
        $this->storeCredentials(owner: CourierOwner::vendor($seller->id, BusinessModule::RETAIL));

        foreach ([$this->openAdminSetup(businessModule: BusinessModule::RETAIL), $this->openVendorSetup(seller: $seller, businessModule: BusinessModule::RETAIL)] as $response) {
            $response->assertOk()
                ->assertDontSee($this->secret, false)
                ->assertDontSee('client-id-visible', false)
                ->assertDontSee('saved-merchant@shop.test', false);
        }
    }

    public function test_demo_mode_refuses_a_save_and_keeps_the_stored_credentials(): void
    {
        config(['app.mode' => 'demo']);
        $this->storeCredentials(owner: CourierOwner::platform(BusinessModule::RETAIL));

        $this->actingAs($this->masterAdmin(), 'admin')
            ->put(route('admin.settings.courier.config.update'), [
                ...$this->formInput(),
                'credentials' => [...$this->submittedCredentials(), 'client_secret' => 'changed-in-demo'],
            ])
            ->assertRedirect(route('admin.settings.courier.config.index'));

        $this->assertSame($this->secret, $this->storedSetting(owner: CourierOwner::platform(BusinessModule::RETAIL))->credentials['client_secret']);
    }

    public function test_the_values_the_screen_shows_pass_the_connection_test_validation(): void
    {
        $this->storeCredentials(owner: CourierOwner::platform(BusinessModule::RETAIL));

        $response = $this->actingAs($this->masterAdmin(), 'admin')
            ->postJson(route('admin.settings.courier.config.connection-test'), [
                ...$this->formInput(),
                'credentials' => $this->storedCredentials(),
            ]);

        $this->assertNotSame(422, $response->getStatusCode(), (string) $response->getContent());
    }

    public function test_clearing_an_optional_secret_on_the_panel_removes_it(): void
    {
        $owner = CourierOwner::platform(BusinessModule::RETAIL);
        $this->storeCredentials(owner: $owner, extra: ['webhook_secret' => 'old-webhook-secret']);

        $this->actingAs($this->masterAdmin(), 'admin')
            ->put(route('admin.settings.courier.config.update'), [
                ...$this->formInput(),
                'credentials' => [...$this->storedCredentials(), 'webhook_secret' => ''],
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('', (string) ($this->storedSetting(owner: $owner)->credentials['webhook_secret'] ?? ''));
    }

    private function openAdminSetup(string $businessModule): TestResponse
    {
        return $this->actingAs($this->masterAdmin(), 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.settings.courier.config.index', ['business_module' => $businessModule]));
    }

    private function openVendorSetup(Seller $seller, string $businessModule): TestResponse
    {
        foreach ([BusinessModule::RETAIL, BusinessModule::WHOLESALE] as $module) {
            DB::table('business_settings')->updateOrInsert(
                ['type' => DeliveryPartnerSetting::vendorSetupKey(businessModule: $module)],
                ['value' => '1'],
            );
        }
        Cache::flush();
        RequestMemo::flush();

        return $this->actingAs($seller, 'seller')
            ->withSession(['local' => 'en'])
            ->get(route('vendor.courier.config.index', ['business_module' => $businessModule]));
    }

    private function storeCredentials(CourierOwner $owner, array $extra = []): void
    {
        CourierProviderSetting::query()->forOwner($owner)->where('provider', self::PROVIDER)->delete();
        CourierProviderSetting::query()->create([
            'owner_type' => $owner->type,
            'owner_id' => $owner->id,
            'business_module' => $owner->businessModule,
            'provider' => self::PROVIDER,
            'is_active' => false,
            'credentials' => [...$this->storedCredentials(), ...$extra],
            'settings' => ['environment' => 'sandbox', 'country' => 'NP'],
        ]);
    }

    private function storedSetting(CourierOwner $owner): CourierProviderSetting
    {
        return CourierProviderSetting::query()->forOwner($owner)->where('provider', self::PROVIDER)->firstOrFail();
    }

    private function formInput(): array
    {
        return [
            'provider' => self::PROVIDER,
            'business_module' => BusinessModule::RETAIL,
            'is_enabled' => 0,
            'environment' => 'sandbox',
            'country' => 'NP',
        ];
    }

    private function submittedCredentials(): array
    {
        return [
            'client_id' => 'client-id-visible',
            'client_secret' => 'x-secret',
            'username' => 'saved-merchant@shop.test',
            'password' => 'x-password',
        ];
    }

    private function storedCredentials(): array
    {
        return [
            'client_id' => 'client-id-visible',
            'client_secret' => $this->secret,
            'username' => 'saved-merchant@shop.test',
            'password' => $this->secret,
        ];
    }

    private function masterAdmin(): Admin
    {
        return Admin::query()->where('admin_role_id', 1)->firstOrFail();
    }

    private function approvedSeller(): Seller
    {
        $seller = Seller::query()
            ->where('status', 'approved')
            ->where('id', '!=', self::IN_HOUSE_SELLER_ID)
            ->whereHas('shops', fn ($shops) => $shops->where('author_type', 'vendor'))
            ->orderBy('id')
            ->first();

        if ($seller === null) {
            $this->markTestSkipped('Test database has no approved seller with a vendor shop.');
        }

        return $seller;
    }

    private function stubPanelLayouts(): void
    {
        foreach (self::STUB_LAYOUTS as $layout) {
            $path = self::STUB_VIEW_ROOT.'/'.$layout.'.blade.php';

            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0755, true);
            }

            file_put_contents($path, "@yield('content')@stack('script')");
        }

        View::getFinder()->prependLocation(self::STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }
}

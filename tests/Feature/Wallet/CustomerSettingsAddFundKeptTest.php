<?php

namespace Tests\Feature\Wallet;

use App\Models\Admin;
use App\Models\BusinessSetting;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\View;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CustomerSettingsAddFundKeptTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/customer-settings-views';

    private const STUB_LAYOUT = 'layouts/admin/app';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        config(['app.mode' => 'live']);

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $path = self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php';

        if (is_file($path)) {
            unlink($path);
        }

        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_saving_with_the_wallet_off_keeps_the_add_fund_choice(): void
    {
        $this->storeSetting(type: 'add_funds_to_wallet', value: 1);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.settings.business-settings.customer-settings'), [])
            ->assertRedirect();

        $this->assertSame('0', (string) BusinessSetting::query()->where('type', 'wallet_status')->value('value'));
        $this->assertSame('1', (string) BusinessSetting::query()->where('type', 'add_funds_to_wallet')->value('value'));
    }

    public function test_saving_with_the_wallet_on_and_add_fund_unticked_turns_add_fund_off(): void
    {
        $this->storeSetting(type: 'add_funds_to_wallet', value: 1);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.settings.business-settings.customer-settings'), ['customer_wallet' => 1])
            ->assertRedirect();

        $this->assertSame('0', (string) BusinessSetting::query()->where('type', 'add_funds_to_wallet')->value('value'));
    }

    public function test_the_add_fund_switch_shows_the_stored_choice_while_the_wallet_is_off(): void
    {
        $this->storeSetting(type: 'wallet_status', value: 0);
        $this->storeSetting(type: 'add_funds_to_wallet', value: 1);
        $this->stubAdminLayout();

        $html = $this->actingAs($this->admin(), 'admin')
            ->get(route('admin.settings.business-settings.customer-settings'))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/name="add_funds_to_wallet" id="add-funds-to-wallet"\s+checked\s+disabled/', $html);
    }

    private function storeSetting(string $type, int $value): void
    {
        BusinessSetting::query()->updateOrInsert(['type' => $type], ['value' => $value]);
        forgetWebConfig();
    }

    private function stubAdminLayout(): void
    {
        $path = self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php';

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, "@yield('content')@stack('script')");

        View::getFinder()->prependLocation(self::STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
    }
}

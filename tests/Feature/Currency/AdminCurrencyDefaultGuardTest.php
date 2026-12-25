<?php

namespace Tests\Feature\Currency;

use App\Http\Middleware\ActivationCheckMiddleware;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Services\New\CurrencyService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsCurrencies;
use Tests\TestCase;

class AdminCurrencyDefaultGuardTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsCurrencies;

    private const FULL_ACCESS_ID = 900941;

    private const DEFAULT_CODE = 'ZZD';

    private const OTHER_CODE = 'ZZO';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->withoutMiddleware([ActivationCheckMiddleware::class, CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
        $this->pinCurrencies(rates: ['USD' => 1, self::DEFAULT_CODE => 50, self::OTHER_CODE => 2], defaultCode: self::DEFAULT_CODE);
    }

    public function test_the_system_default_currency_is_not_deleted_whatever_its_id(): void
    {
        $defaultId = $this->currencyId(code: self::DEFAULT_CODE);
        $this->assertGreaterThan(7, $defaultId);

        $this->actingAs($this->fullAccessAdmin(), 'admin')
            ->post(route('admin.settings.system-setup.currency.delete'), ['id' => $defaultId])
            ->assertRedirect();

        $this->assertDatabaseHas('currencies', ['id' => $defaultId]);
    }

    public function test_a_currency_that_is_not_the_default_is_still_deleted(): void
    {
        $otherId = $this->currencyId(code: self::OTHER_CODE);

        $this->actingAs($this->fullAccessAdmin(), 'admin')
            ->post(route('admin.settings.system-setup.currency.delete'), ['id' => $otherId])
            ->assertRedirect();

        $this->assertDatabaseMissing('currencies', ['id' => $otherId]);
    }

    public function test_the_system_default_currency_cannot_be_turned_off(): void
    {
        $defaultId = $this->currencyId(code: self::DEFAULT_CODE);

        $this->actingAs($this->fullAccessAdmin(), 'admin')
            ->withSession(['local' => 'en'])
            ->postJson(route('admin.settings.system-setup.currency.status'), ['id' => $defaultId, 'status' => 0])
            ->assertOk()
            ->assertJson(['status' => 0, 'message' => 'Default currency cannot be turned off']);

        $this->assertSame(1, (int) DB::table('currencies')->where('id', $defaultId)->value('status'));
    }

    public function test_a_failing_rate_rolls_back_the_default_and_every_rate(): void
    {
        $defaultId = $this->currencyId(code: self::DEFAULT_CODE);
        $otherId = $this->currencyId(code: self::OTHER_CODE);
        $currencyService = Mockery::mock(app(CurrencyService::class));
        $currencyService->shouldReceive('updateExchangeRates')->once()->andThrow(new RuntimeException('rate write failed'));
        $this->app->instance(CurrencyService::class, $currencyService);

        $this->actingAs($this->fullAccessAdmin(), 'admin')
            ->post(route('admin.settings.system-setup.currency.system-currency-update'), [
                'default_currency_id' => $otherId,
                'exchange_rate' => [self::DEFAULT_CODE => 25],
            ])
            ->assertServerError();

        $this->assertSame((string) $defaultId, (string) DB::table('business_settings')->where('type', 'system_default_currency')->value('value'));
        $this->assertSame(50.0, (float) DB::table('currencies')->where('id', $defaultId)->value('exchange_rate'));
    }

    public function test_a_valid_system_currency_save_stores_the_default_and_the_rates(): void
    {
        $otherId = $this->currencyId(code: self::OTHER_CODE);

        $this->actingAs($this->fullAccessAdmin(), 'admin')
            ->post(route('admin.settings.system-setup.currency.system-currency-update'), [
                'default_currency_id' => $otherId,
                'exchange_rate' => [self::OTHER_CODE => 1, self::DEFAULT_CODE => 25, 'USD' => 0.5],
            ])
            ->assertRedirect(route('admin.settings.system-setup.currency.view'));

        $this->assertSame((string) $otherId, (string) DB::table('business_settings')->where('type', 'system_default_currency')->value('value'));
        $this->assertSame(25.0, (float) DB::table('currencies')->where('code', self::DEFAULT_CODE)->value('exchange_rate'));
        $this->assertSame(0.5, (float) DB::table('currencies')->where('code', 'USD')->value('exchange_rate'));
    }

    public function test_a_zero_rate_is_refused_before_anything_is_written(): void
    {
        $defaultId = $this->currencyId(code: self::DEFAULT_CODE);

        $this->actingAs($this->fullAccessAdmin(), 'admin')
            ->post(route('admin.settings.system-setup.currency.system-currency-update'), [
                'default_currency_id' => $this->currencyId(code: self::OTHER_CODE),
                'exchange_rate' => [self::DEFAULT_CODE => 0],
            ])
            ->assertRedirect();

        $this->assertSame((string) $defaultId, (string) DB::table('business_settings')->where('type', 'system_default_currency')->value('value'));
    }

    public function test_the_last_active_currency_is_neither_deleted_nor_turned_off(): void
    {
        $otherId = $this->currencyId(code: self::OTHER_CODE);
        DB::table('currencies')->where('id', '!=', $otherId)->update(['status' => 0]);
        $admin = $this->fullAccessAdmin();

        $this->actingAs($admin, 'admin')->withSession(['local' => 'en'])
            ->post(route('admin.settings.system-setup.currency.delete'), ['id' => $otherId])
            ->assertRedirect();

        $this->assertDatabaseHas('currencies', ['id' => $otherId, 'status' => 1]);

        $this->actingAs($admin, 'admin')->withSession(['local' => 'en'])
            ->postJson(route('admin.settings.system-setup.currency.status'), ['id' => $otherId, 'status' => 0])
            ->assertOk()
            ->assertJson(['status' => 0, 'message' => 'You cannot disable all currencies.']);

        $this->assertSame(1, (int) DB::table('currencies')->where('id', $otherId)->value('status'));
    }

    public function test_an_inactive_currency_cannot_become_the_default(): void
    {
        $defaultId = $this->currencyId(code: self::DEFAULT_CODE);
        $otherId = $this->currencyId(code: self::OTHER_CODE);
        DB::table('currencies')->where('id', $otherId)->update(['status' => 0]);

        $this->actingAs($this->fullAccessAdmin(), 'admin')->withSession(['local' => 'en'])
            ->post(route('admin.settings.system-setup.currency.system-currency-update'), [
                'default_currency_id' => $otherId,
                'exchange_rate' => [self::OTHER_CODE => 1],
            ])
            ->assertRedirect();

        $this->assertSame((string) $defaultId, (string) DB::table('business_settings')->where('type', 'system_default_currency')->value('value'));

        DB::table('business_settings')->where('type', 'currency_model')->update(['value' => 'single_currency']);
        $this->forgetCurrencyState();

        $this->actingAs($this->fullAccessAdmin(), 'admin')->withSession(['local' => 'en'])
            ->postJson(route('admin.settings.system-setup.currency.check-currency-update'), ['code' => self::OTHER_CODE])
            ->assertOk()
            ->assertJson(['message' => 'Turn the currency on before making it the default']);

        $this->assertSame((string) $defaultId, (string) DB::table('business_settings')->where('type', 'system_default_currency')->value('value'));
    }

    public function test_exchange_rates_that_are_not_a_list_are_refused(): void
    {
        $this->actingAs($this->fullAccessAdmin(), 'admin')->withSession(['local' => 'en'])
            ->from(route('admin.settings.system-setup.currency.view'))
            ->post(route('admin.settings.system-setup.currency.system-currency-update'), [
                'default_currency_id' => $this->currencyId(code: self::OTHER_CODE),
                'exchange_rate' => 'not-a-list',
            ])
            ->assertRedirect()
            ->assertSessionHasErrors(['exchange_rate' => 'Exchange rates must be a list']);
    }

    private function currencyId(string $code): int
    {
        return (int) DB::table('currencies')->where('code', $code)->value('id');
    }

    private function fullAccessAdmin(): Admin
    {
        DB::table('admins')->updateOrInsert(
            ['id' => self::FULL_ACCESS_ID],
            [
                'name' => 'Currency test super admin',
                'email' => 'currency-test-super@example.test',
                'password' => bcrypt('currency-test-super'),
                'admin_role_id' => 1,
                'status' => 1,
            ]
        );

        return Admin::query()->findOrFail(self::FULL_ACCESS_ID);
    }
}

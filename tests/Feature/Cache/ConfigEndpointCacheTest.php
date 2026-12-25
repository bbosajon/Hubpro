<?php

namespace Tests\Feature\Cache;

use App\Enums\GlobalConstant;
use App\Http\Controllers\Admin\Settings\BusinessSettingsController;
use App\Services\Cache\AppCache;
use App\Services\New\CurrencyService;
use App\Services\New\SettingService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Cache\Concerns\PhaseSevenBaselines;
use Tests\Feature\Concerns\PinsActiveLanguages;
use Tests\TestCase;

class ConfigEndpointCacheTest extends TestCase
{
    use DatabaseTransactions;
    use PhaseSevenBaselines;
    use PinsActiveLanguages;

    private const CONFIG_URI = 'api/v6/config';

    private const VOLATILE_KEYS = ['_volatile_fields_stripped'];

    private const VOLATILE_UPLOAD_LIMIT_KEYS = ['server_upload_max_filesize', 'server_post_max_size'];

    protected function setUp(): void
    {
        parent::setUp();

        AppCache::forgetAll();
    }

    public static function baselineLocales(): array
    {
        return ['en' => ['en'], 'ar' => ['ar']];
    }

    #[DataProvider('baselineLocales')]
    public function test_cold_and_warm_responses_equal_the_phase_seven_baseline(string $locale): void
    {
        $this->activateLanguages(codes: array_keys(self::baselineLocales()));

        $expected = $this->withoutDataDriftedFields($this->baseline($locale));

        $cold = $this->withoutDataDriftedFields($this->normalize($this->getJson(self::CONFIG_URI, ['lang' => $locale])->assertOk()->json()));
        $warm = $this->withoutDataDriftedFields($this->normalize($this->getJson(self::CONFIG_URI, ['lang' => $locale])->assertOk()->json()));

        $this->assertSame($expected, $cold);
        $this->assertSame($cold, $warm);
    }

    public function test_warm_call_runs_zero_queries_for_the_cached_part(): void
    {
        $this->getJson(self::CONFIG_URI)->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->getJson(self::CONFIG_URI)->assertOk();

        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame(0, $queries);
    }

    public function test_turning_maintenance_on_is_visible_on_the_next_call_without_any_other_save(): void
    {
        $before = $this->getJson(self::CONFIG_URI)->assertOk()->json('content.maintenance');
        $this->assertFalse($before['status']);

        $this->callUpdateSystemMode([
            'maintenance_mode' => 1,
            'user_website' => 1,
            'maintenance_duration' => 'until_change',
        ]);

        $after = $this->getJson(self::CONFIG_URI)->assertOk()->json('content.maintenance');

        $this->assertTrue($after['status']);
        $this->assertTrue($after['systems']['user_website']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function callUpdateSystemMode(array $data): void
    {
        $request = Request::create(
            uri: '/admin/settings/business-settings/maintenance-mode',
            method: 'POST',
            parameters: $data,
            server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'],
        );

        app(BusinessSettingsController::class)->updateSystemMode($request);

        RequestMemo::forgetPrefixed(prefix: 'web-config:');
    }

    public function test_turning_off_a_payment_gateway_is_visible_on_the_next_call_without_any_other_save(): void
    {
        $settingService = app(SettingService::class);
        $gateway = $settingService->findByKeyName(keyName: GlobalConstant::DEFAULT_PAYMENT_GATEWAYS[0], settingsType: SettingService::PAYMENT_CONFIG_TYPE);
        $this->assertNotNull($gateway);

        $settingService->updateStatus(id: $gateway->id, status: true);

        $before = collect($this->getJson(self::CONFIG_URI)->assertOk()->json('content.payment.methods'));
        $this->assertTrue($before->contains('key_name', $gateway->key_name));

        $settingService->updateStatus(id: $gateway->id, status: false);

        $after = collect($this->getJson(self::CONFIG_URI)->assertOk()->json('content.payment.methods'));
        $this->assertFalse($after->contains('key_name', $gateway->key_name));
    }

    public function test_changing_a_currency_status_is_visible_on_the_next_call_without_any_other_save(): void
    {
        $currencyService = app(CurrencyService::class);
        $currency = $currencyService->findBy(params: ['status' => 1]);
        $this->assertNotNull($currency);

        $before = collect($this->getJson(self::CONFIG_URI)->assertOk()->json('content.currency.list'))->firstWhere('id', $currency->id);
        $this->assertTrue($before['status']);

        $currencyService->updateStatus(id: $currency->id, status: false);

        $after = collect($this->getJson(self::CONFIG_URI)->assertOk()->json('content.currency.list'))->firstWhere('id', $currency->id);
        $this->assertFalse($after['status']);
    }

    private function withoutDataDriftedFields(array $payload): array
    {
        if (isset($payload['content']['auction']['upcoming_visibility_duration'])) {
            $payload['content']['auction']['upcoming_visibility_duration'] = null;
        }

        return $payload;
    }

    private function baseline(string $locale): array
    {
        return $this->normalize($this->phaseSevenBaseline(
            name: 'config-'.$locale,
            capture: fn (): array => $this->getJson(self::CONFIG_URI, ['lang' => $locale])->assertOk()->json(),
        ));
    }

    private function normalize(mixed $value): mixed
    {
        if (is_string($value)) {
            return preg_replace('#^https?://[^/]+#', '', $value);
        }

        if (! is_array($value)) {
            return $value;
        }

        $value = array_diff_key($value, array_flip(self::VOLATILE_KEYS));

        if (array_intersect_key($value, array_flip(self::VOLATILE_UPLOAD_LIMIT_KEYS)) !== []) {
            foreach (self::VOLATILE_UPLOAD_LIMIT_KEYS as $key) {
                if (array_key_exists($key, $value)) {
                    $value[$key] = null;
                }
            }
        }

        return array_map(fn (mixed $item): mixed => $this->normalize($item), $value);
    }
}

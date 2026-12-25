<?php

namespace Tests\Feature\Courier;

use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Modules\Courier\CourierProviders\CourierProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Admin\Concerns\InteractsWithConnectionTests;
use Tests\TestCase;

class CourierConnectionCheckTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithConnectionTests;

    private const ROUTE = 'admin.settings.courier.config.connection-test';

    private const SECRET = 'courier-secret-value-789';

    protected function setUp(): void
    {
        parent::setUp();

        if (! addon_published_status('Courier')) {
            $this->markTestSkipped('Courier addon is not published.');
        }

        Cache::flush();
        Http::preventStrayRequests();
        config(['app.mode' => 'live']);
    }

    #[Test]
    public function pathao_credentials_with_the_configured_store_pass_without_caching_a_token(): void
    {
        Http::fake([
            '*/aladdin/api/v1/issue-token' => Http::response(['access_token' => 'token-1', 'expires_in' => 3000]),
            '*/aladdin/api/v1/stores' => Http::response(['data' => ['data' => [['store_id' => 77, 'store_name' => 'Main', 'store_address' => 'Dhaka']]]]),
        ]);
        $writtenKeys = [];
        Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$writtenKeys): void {
            $writtenKeys[] = $event->key;
        });

        $response = $this->postTest(self::ROUTE, $this->courierInput(provider: 'pathao', credentials: ['store_id' => '77']));

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('checks.0.state', CourierProvider::CONNECTION_STATE_PASSED)
            ->assertJsonPath('checks.1.state', CourierProvider::CONNECTION_STATE_PASSED);
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
        $this->assertSame([], array_values(array_filter($writtenKeys, fn (string $key): bool => str_contains($key, 'courier.pathao.token'))));
    }

    #[Test]
    public function a_pathao_store_id_that_is_not_on_the_account_fails_the_store_check(): void
    {
        Http::fake([
            '*/aladdin/api/v1/issue-token' => Http::response(['access_token' => 'token-1', 'expires_in' => 3000]),
            '*/aladdin/api/v1/stores' => Http::response(['data' => ['data' => [['store_id' => 77, 'store_name' => 'Main', 'store_address' => 'Dhaka']]]]),
        ]);

        $response = $this->postTest(self::ROUTE, $this->courierInput(provider: 'pathao', credentials: ['store_id' => '99']));

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', translate('The credentials work, but the pickup store ID is not on this account.'))
            ->assertJsonPath('checks.0.state', CourierProvider::CONNECTION_STATE_PASSED)
            ->assertJsonPath('checks.1.state', CourierProvider::CONNECTION_STATE_FAILED);
    }

    #[Test]
    public function pathao_credentials_the_carrier_rejects_fail_the_credentials_check(): void
    {
        Http::fake(['*/aladdin/api/v1/issue-token' => Http::response(['message' => 'Invalid credentials'], 401)]);

        $response = $this->postTest(self::ROUTE, $this->courierInput(provider: 'pathao'));

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', translate('The credentials were rejected. Check them and try again.'))
            ->assertJsonPath('checks.0.state', CourierProvider::CONNECTION_STATE_FAILED)
            ->assertJsonPath('checks.1.state', CourierProvider::CONNECTION_STATE_NOT_CHECKED);
    }

    #[Test]
    public function a_wrong_shiprocket_password_is_not_hidden_by_a_cached_token_for_the_same_email(): void
    {
        $input = $this->courierInput(provider: 'shiprocket', environment: CourierProvider::ENVIRONMENT_LIVE);
        Cache::put('courier.shiprocket.token.'.md5($input['credentials']['email'].'|https://apiv2.shiprocket.in'), 'still-valid-token', 3600);
        Http::fake(['*/v1/external/auth/login' => Http::response(['message' => 'Invalid email and password combination'], 401)]);

        $response = $this->postTest(self::ROUTE, $input);

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('checks.0.state', CourierProvider::CONNECTION_STATE_FAILED);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/v1/external/auth/login'));
    }

    #[Test]
    public function a_carrier_that_is_down_is_reported_as_unavailable_rather_than_as_wrong_credentials(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Service is currently unreachable'], 503)]);

        $response = $this->postTest(self::ROUTE, $this->courierInput(provider: 'redx'));

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', translate('The provider did not answer. Try again in a moment.'));
    }

    #[Test]
    public function dhl_login_counts_as_accepted_when_only_the_rate_request_is_refused(): void
    {
        Http::fake(['*/rates*' => Http::response(['detail' => 'Invalid postal code'], 400)]);

        $this->postTest(self::ROUTE, $this->courierInput(provider: 'dhl'))
            ->assertOk()
            ->assertJsonPath('status', 'success');
    }

    #[Test]
    public function a_dhl_login_the_carrier_rejects_fails(): void
    {
        Http::fake(['*/rates*' => Http::response(['detail' => 'Unauthorized'], 401)]);

        $this->postTest(self::ROUTE, $this->courierInput(provider: 'dhl'))
            ->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('checks.0.state', CourierProvider::CONNECTION_STATE_FAILED);
    }

    #[Test]
    public function lalamove_signs_the_city_list_request_with_the_typed_key(): void
    {
        Http::fake(['*/v3/cities' => Http::response(['data' => []])]);

        $this->postTest(self::ROUTE, $this->courierInput(provider: 'lalamove'))
            ->assertOk()
            ->assertJsonPath('status', 'success');
        Http::assertSent(fn ($request): bool => str_starts_with((string) $request->header('Authorization')[0], 'hmac value-api_key:'));
    }

    #[Test]
    public function a_tcs_sandbox_using_test_data_reports_a_warning_without_calling_tcs(): void
    {
        Http::fake();

        $response = $this->postTest(self::ROUTE, $this->courierInput(provider: 'tcs', credentials: ['enable_simulation' => '1', 'client_id' => 'client', 'client_secret' => self::SECRET]));

        $response->assertOk()
            ->assertJsonPath('status', 'warning')
            ->assertJsonPath('message', translate('The fields look complete. Sandbox mode uses test data, so switch to live to check the real account.'));
        Http::assertNothingSent();
    }

    #[Test]
    public function a_courier_without_a_safe_check_reports_a_warning_without_calling_it(): void
    {
        Http::fake();

        $this->postTest(self::ROUTE, $this->courierInput(provider: 'delhivery'))
            ->assertOk()
            ->assertJsonPath('status', 'warning')
            ->assertJsonPath('message', translate('The fields look complete. This delivery partner can only be checked by booking a parcel.'));
        Http::assertNothingSent();
    }

    #[Test]
    public function a_courier_test_with_a_missing_required_credential_is_refused(): void
    {
        Http::fake();
        $input = $this->courierInput(provider: 'pathao');
        $input['credentials']['client_id'] = '';

        $this->postTest(self::ROUTE, $input)->assertStatus(422);
        Http::assertNothingSent();
    }

    #[Test]
    public function a_courier_secret_left_blank_is_refused_even_when_one_is_saved(): void
    {
        Http::fake();
        $input = $this->courierInput(provider: 'pathao');
        $secretField = $this->firstRequiredSecretField(provider: 'pathao');
        $this->saveCourierInput(input: $input);
        $input['credentials'][$secretField] = '';

        $this->postTest(self::ROUTE, $input)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['credentials.'.$secretField]);
        Http::assertNothingSent();
    }

    #[Test]
    public function an_employee_without_third_party_settings_permission_cannot_test_a_courier(): void
    {
        Http::fake();

        $this->assertEveryRouteRefusesAnEmployeeWithoutThePermission(routes: [self::ROUTE => []]);

        Http::assertNothingSent();
    }

    private function firstRequiredSecretField(string $provider): string
    {
        foreach (app(config('courier.providers')[$provider])->credentialFields() as $field) {
            if (! empty($field['required']) && ($field['type'] ?? 'text') === 'password') {
                return (string) $field['key'];
            }
        }

        $this->markTestSkipped("{$provider} has no required secret field.");
    }

    private function saveCourierInput(array $input): void
    {
        $response = $this->actingAs($this->masterAdmin(), 'admin')
            ->withSession(['local' => 'en'])
            ->put(route('admin.settings.courier.config.update'), $input);

        $this->assertTrue($response->isRedirection() || $response->isSuccessful(), 'saving the courier settings failed');
        $response->assertSessionHasNoErrors();
    }

    private function courierInput(string $provider, array $credentials = [], string $environment = CourierProvider::ENVIRONMENT_SANDBOX): array
    {
        $driver = app(config('courier.providers')[$provider]);
        $driver->setEnvironment($environment);
        $filled = [];

        foreach ($driver->credentialFields() as $field) {
            if (empty($field['required'])) {
                continue;
            }

            $filled[$field['key']] = ($field['type'] ?? 'text') === 'select'
                ? (string) ($field['options'][0]['id'] ?? '')
                : (($field['type'] ?? 'text') === 'password' ? self::SECRET : 'value-'.$field['key']);
        }

        return [
            'provider' => $provider,
            'environment' => $environment,
            'country' => $driver->country(),
            'is_enabled' => 1,
            'credentials' => array_merge($filled, $credentials),
        ];
    }
}

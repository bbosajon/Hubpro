<?php

namespace Tests\Feature\Admin;

use App\Enums\ConnectionTestOutcome;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Admin\Concerns\InteractsWithConnectionTests;
use Tests\TestCase;

class WebhookAndBrowserKeyConnectionCheckTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithConnectionTests;

    private const ERP_ROUTE = 'admin.settings.third-party.erp.connection-test';

    private const RECAPTCHA_ROUTE = 'admin.settings.third-party.recaptcha.connection-test';

    private const PROBE_ROUTE = 'admin.settings.third-party.connection-probe';

    private const PUBLIC_WEBHOOK = 'https://8.8.8.8/erp/webhook';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['app.mode' => 'live']);
    }

    #[Test]
    public function an_erp_webhook_that_answers_the_ping_passes(): void
    {
        Http::fake([self::PUBLIC_WEBHOOK => Http::response(['ok' => true])]);

        $this->postTest(self::ERP_ROUTE, ['webhook_url' => self::PUBLIC_WEBHOOK])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('checks.2.state', ConnectionTestOutcome::STATE_PASSED);
        Http::assertSent(fn ($request): bool => $request->hasHeader('X-Webhook-Event', 'ping') && $request['event'] === 'ping');
    }

    #[Test]
    public function an_erp_webhook_that_rejects_the_unsigned_ping_passes_with_a_warning(): void
    {
        Http::fake([self::PUBLIC_WEBHOOK => Http::response(['message' => 'Invalid signature'], 401)]);

        $this->postTest(self::ERP_ROUTE, ['webhook_url' => self::PUBLIC_WEBHOOK])
            ->assertOk()
            ->assertJsonPath('status', 'warning')
            ->assertJsonPath('checks.1.state', ConnectionTestOutcome::STATE_PASSED)
            ->assertJsonPath('checks.2.state', ConnectionTestOutcome::STATE_WARNING);
    }

    #[Test]
    public function an_erp_webhook_on_a_private_or_plain_http_address_is_refused_before_any_request(): void
    {
        Http::fake();

        foreach (['https://127.0.0.1/hook', 'https://169.254.169.254/latest', 'http://8.8.8.8/hook'] as $url) {
            $this->postTest(self::ERP_ROUTE, ['webhook_url' => $url])
                ->assertOk()
                ->assertJsonPath('status', 'error')
                ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_FAILED);
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function an_erp_webhook_that_cannot_be_reached_fails_on_the_reached_check(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $this->postTest(self::ERP_ROUTE, ['webhook_url' => self::PUBLIC_WEBHOOK])
            ->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_PASSED)
            ->assertJsonPath('checks.1.state', ConnectionTestOutcome::STATE_FAILED);
    }

    #[Test]
    public function a_recaptcha_token_from_the_browser_that_google_verifies_proves_both_keys(): void
    {
        Http::fake(['www.google.com/recaptcha/*' => Http::response(['success' => true, 'score' => 0.9, 'hostname' => parse_url(route(self::RECAPTCHA_ROUTE), PHP_URL_HOST)])]);

        $this->postTest(self::RECAPTCHA_ROUTE, ['secret_key' => 'secret', 'browser_probe_status' => 'passed', 'browser_probe_token' => 'browser-token'])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_PASSED)
            ->assertJsonPath('checks.2.state', ConnectionTestOutcome::STATE_PASSED)
            ->assertJsonPath('checks.3.state', ConnectionTestOutcome::STATE_PASSED);
        Http::assertSent(fn ($request): bool => $request['response'] === 'browser-token');
    }

    #[Test]
    public function a_recaptcha_token_issued_for_another_domain_passes_with_a_domain_warning(): void
    {
        Http::fake(['www.google.com/recaptcha/*' => Http::response(['success' => true, 'hostname' => 'other-shop.example'])]);

        $this->postTest(self::RECAPTCHA_ROUTE, ['secret_key' => 'secret', 'browser_probe_status' => 'passed', 'browser_probe_token' => 'browser-token'])
            ->assertOk()
            ->assertJsonPath('status', 'warning')
            ->assertJsonPath('checks.3.state', ConnectionTestOutcome::STATE_WARNING);
    }

    #[Test]
    public function a_recaptcha_site_key_from_another_site_fails_the_key_pair_check(): void
    {
        Http::fake(['www.google.com/recaptcha/*' => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);

        $this->postTest(self::RECAPTCHA_ROUTE, ['secret_key' => 'secret', 'browser_probe_status' => 'passed', 'browser_probe_token' => 'browser-token'])
            ->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', translate('The site key and secret key do not belong together. Use both keys from the same reCAPTCHA site.'))
            ->assertJsonPath('checks.1.state', ConnectionTestOutcome::STATE_PASSED)
            ->assertJsonPath('checks.2.state', ConnectionTestOutcome::STATE_FAILED);
    }

    #[Test]
    public function a_recaptcha_site_key_the_browser_could_not_load_fails_and_still_checks_the_secret(): void
    {
        Http::fake(['www.google.com/recaptcha/*' => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);

        $this->postTest(self::RECAPTCHA_ROUTE, ['secret_key' => 'secret', 'browser_probe_status' => 'failed', 'browser_probe_token' => ''])
            ->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', translate('Google rejected the site key on this website. Check the key and that this domain is added to it.'))
            ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_FAILED)
            ->assertJsonPath('checks.1.state', ConnectionTestOutcome::STATE_PASSED);
    }

    #[Test]
    public function the_probe_page_loads_only_its_script_and_is_refused_to_an_employee_without_permission(): void
    {
        $this->actingAs($this->masterAdmin(), 'admin')->get(route(self::PROBE_ROUTE))
            ->assertOk()
            ->assertSee('js/third-party/connection-probe.js', false)
            ->assertDontSee('maps.googleapis.com', false);

        $employee = $this->employeeHolding(permissions: ['retail.dashboard']);
        $response = $this->actingAs($employee, 'admin')->get(route(self::PROBE_ROUTE));

        $this->assertTrue($response->isRedirection() || $response->getStatusCode() === 403);
    }

    #[Test]
    public function an_employee_without_third_party_settings_permission_cannot_ping_a_webhook(): void
    {
        Http::fake();

        $this->assertEveryRouteRefusesAnEmployeeWithoutThePermission(routes: [self::ERP_ROUTE => []]);

        Http::assertNothingSent();
    }

    #[Test]
    public function the_pages_show_the_browser_checks_and_the_webhook_ping(): void
    {
        $this->stubAdminLayout();
        $admin = $this->masterAdmin();

        $this->actingAs($admin, 'admin')->withSession(['local' => 'en'])->get(route('admin.settings.third-party.map-api'))
            ->assertOk()
            ->assertSee('data-browser-probe="maps"', false)
            ->assertSee('data-probe-key-field="map_api_key"', false)
            ->assertSee('data-route="'.route('admin.settings.third-party.map-api.connection-test').'"', false);
        $this->actingAs($admin, 'admin')->withSession(['local' => 'en'])->get(route('admin.settings.third-party.captcha'))
            ->assertOk()
            ->assertSee('data-browser-probe="recaptcha"', false)
            ->assertSee('data-probe-url="'.route(self::PROBE_ROUTE).'"', false);
        $this->actingAs($admin, 'admin')->withSession(['local' => 'en'])->get(route('admin.settings.third-party.erp.index'))
            ->assertOk()
            ->assertSee('data-route="'.route(self::ERP_ROUTE).'"', false);
    }
}

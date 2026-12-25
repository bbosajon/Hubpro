<?php

namespace Tests\Feature\Admin;

use App\Enums\ConnectionTestOutcome;
use App\Services\New\MailService;
use App\Services\New\StorageConnectionService;
use Aws\Command;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use Modules\AI\app\Services\New\AISettingService;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Tests\Feature\Admin\Concerns\InteractsWithConnectionTests;
use Tests\TestCase;

class ThirdPartyConnectionCheckTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithConnectionTests;

    private const SECRET = 'connection-secret-value-123';

    private const PUBLIC_HOST = '8.8.8.8';

    private const PAGE_TEST_ROUTES = [
        'admin.settings.third-party.captcha' => 'admin.settings.third-party.recaptcha.connection-test',
        'admin.settings.third-party.mail.index' => 'admin.settings.third-party.mail.connection-test',
        'admin.settings.third-party.firebase-configuration.setup' => 'admin.settings.third-party.firebase-configuration.connection-test',
        'admin.settings.third-party.storage-connection-settings.index' => 'admin.settings.third-party.storage-connection-settings.connection-test',
        'admin.settings.third-party.map-api' => 'admin.settings.third-party.map-api.connection-test',
        'admin.settings.third-party.ai-setting.index' => 'admin.settings.third-party.ai-setting.connection-test',
    ];

    private const TEST_ROUTES = [
        'admin.settings.third-party.recaptcha.connection-test',
        'admin.settings.third-party.mail.connection-test',
        'admin.settings.third-party.firebase-configuration.connection-test',
        'admin.settings.third-party.storage-connection-settings.connection-test',
        'admin.settings.third-party.map-api.connection-test',
        'admin.settings.third-party.ai-setting.connection-test',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['app.mode' => 'live']);
    }

    #[Test]
    public function every_settings_page_shows_the_test_connection_button_inside_its_form(): void
    {
        $this->stubAdminLayout();

        foreach (self::PAGE_TEST_ROUTES as $pageRoute => $testRoute) {
            $response = $this->actingAs($this->masterAdmin(), 'admin')->withSession(['local' => 'en'])->get(route($pageRoute));

            $response->assertOk();
            $response->assertSee('data-route="'.route($testRoute).'"', false);
            $response->assertSee('connection-test-result', false);
            $response->assertSee('js/third-party/connection-test.js', false);
            $this->assertSame(1, substr_count($response->getContent(), 'js/third-party/connection-test.js'), "{$pageRoute} loads the script more than once");
        }
    }

    #[Test]
    public function a_recaptcha_secret_google_accepts_passes(): void
    {
        Http::fake(['www.google.com/recaptcha/*' => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);

        $response = $this->postTest('admin.settings.third-party.recaptcha.connection-test', ['secret_key' => self::SECRET]);

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_PASSED);
        Http::assertSent(fn ($request): bool => $request['secret'] === self::SECRET && $request['response'] === 'connection-test');
    }

    #[Test]
    public function a_recaptcha_secret_google_rejects_fails_without_echoing_it(): void
    {
        Http::fake(['www.google.com/recaptcha/*' => Http::response(['success' => false, 'error-codes' => ['invalid-input-response', 'invalid-input-secret']])]);
        $before = DB::table('business_settings')->where('type', 'recaptcha')->value('value');

        $response = $this->postTest('admin.settings.third-party.recaptcha.connection-test', ['secret_key' => self::SECRET]);

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', translate('The credentials were rejected. Check them and try again.'))
            ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_FAILED);
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
        $this->assertSame($before, DB::table('business_settings')->where('type', 'recaptcha')->value('value'));
    }

    #[Test]
    public function a_recaptcha_test_without_a_secret_is_refused_by_validation(): void
    {
        Http::fake();

        $response = $this->postTest('admin.settings.third-party.recaptcha.connection-test', ['secret_key' => '']);

        $response->assertStatus(422)->assertJsonPath('errors.0.error_code', 'secret_key');
        Http::assertNothingSent();
    }

    #[Test]
    public function demo_mode_refuses_every_connection_test_without_calling_a_provider(): void
    {
        Http::fake();
        config(['app.mode' => 'demo']);

        $response = $this->postTest('admin.settings.third-party.recaptcha.connection-test', ['secret_key' => self::SECRET]);

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', translate('This option is disabled for demo'));
        Http::assertNothingSent();
    }

    #[Test]
    public function an_employee_without_third_party_settings_permission_cannot_run_any_connection_test(): void
    {
        Http::fake();

        $this->assertEveryRouteRefusesAnEmployeeWithoutThePermission(routes: array_fill_keys(self::TEST_ROUTES, []));

        Http::assertNothingSent();
    }

    #[Test]
    public function the_connection_test_is_rate_limited_per_admin(): void
    {
        Http::fake(['www.google.com/recaptcha/*' => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->postTest('admin.settings.third-party.recaptcha.connection-test', ['secret_key' => self::SECRET])->assertOk();
        }

        $this->postTest('admin.settings.third-party.recaptcha.connection-test', ['secret_key' => self::SECRET])->assertStatus(429);
    }

    #[Test]
    public function an_smtp_login_the_server_accepts_passes_without_sending_mail(): void
    {
        $transport = Mockery::mock(EsmtpTransport::class);
        $transport->shouldReceive('setUsername', 'setPassword', 'setRequireTls')->andReturnSelf();
        $transport->shouldReceive('start')->once();
        $transport->shouldReceive('stop')->once();
        $transport->shouldNotReceive('send');
        $this->bindSmtpTransport(transport: $transport);

        $response = $this->postTest('admin.settings.third-party.mail.connection-test', $this->smtpInput());

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_PASSED)
            ->assertJsonPath('checks.1.state', ConnectionTestOutcome::STATE_PASSED)
            ->assertJsonPath('checks.2.state', ConnectionTestOutcome::STATE_PASSED);
    }

    #[Test]
    public function an_smtp_login_the_server_rejects_fails_on_the_login_check_without_echoing_the_password(): void
    {
        $transport = Mockery::mock(EsmtpTransport::class);
        $transport->shouldReceive('setUsername', 'setPassword', 'setRequireTls')->andReturnSelf();
        $transport->shouldReceive('start')->andThrow(new TransportException('Failed to authenticate on SMTP server with username "user" using password "'.self::SECRET.'"', 535));
        $this->bindSmtpTransport(transport: $transport);

        $response = $this->postTest('admin.settings.third-party.mail.connection-test', $this->smtpInput());

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', translate('The credentials were rejected. Check them and try again.'))
            ->assertJsonPath('checks.2.state', ConnectionTestOutcome::STATE_FAILED);
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
    }

    #[Test]
    public function an_unencrypted_smtp_server_passes_with_a_warning(): void
    {
        $transport = Mockery::mock(EsmtpTransport::class);
        $transport->shouldReceive('setUsername', 'setPassword')->andReturnSelf();
        $transport->shouldReceive('setRequireTls')->with(false)->andReturnSelf();
        $transport->shouldReceive('start', 'stop');
        $this->bindSmtpTransport(transport: $transport);

        $response = $this->postTest('admin.settings.third-party.mail.connection-test', ['encryption' => ''] + $this->smtpInput());

        $response->assertOk()
            ->assertJsonPath('status', 'warning')
            ->assertJsonPath('checks.1.state', ConnectionTestOutcome::STATE_WARNING);
    }

    #[Test]
    public function an_smtp_host_on_a_private_network_is_refused_before_connecting(): void
    {
        $response = $this->postTest('admin.settings.third-party.mail.connection-test', ['host' => '127.0.0.1'] + $this->smtpInput());

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', translate('This address cannot be used. Enter the public host name your provider gave you.'))
            ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_FAILED);
    }

    #[Test]
    public function an_smtp_port_outside_the_mail_ports_is_refused_before_connecting(): void
    {
        $response = $this->postTest('admin.settings.third-party.mail.connection-test', ['port' => 3306] + $this->smtpInput());

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', translate('This port cannot be used. Use the port your provider gave you.'));
    }

    #[Test]
    public function a_firebase_service_account_fcm_accepts_passes_and_warns_on_a_different_project_id(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'token-1']),
            'fcm.googleapis.com/*' => Http::response(['name' => 'projects/demo-project/messages/fake']),
        ]);

        $response = $this->postTest('admin.settings.third-party.firebase-configuration.connection-test', [
            'push_notification_key' => $this->serviceAccountJson(),
            'projectId' => 'another-project',
        ]);

        $response->assertOk()
            ->assertJsonPath('status', 'warning')
            ->assertJsonPath('checks.2.state', ConnectionTestOutcome::STATE_PASSED)
            ->assertJsonPath('checks.3.state', ConnectionTestOutcome::STATE_WARNING);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'fcm.googleapis.com/v1/projects/demo-project/messages:send')
            && $request['validate_only'] === true);
    }

    #[Test]
    public function a_firebase_project_without_the_messaging_api_reports_the_api_is_off(): void
    {
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'token-1']),
            'fcm.googleapis.com/*' => Http::response(['error' => ['status' => 'PERMISSION_DENIED', 'details' => [['reason' => 'SERVICE_DISABLED']]]], 403),
        ]);

        $response = $this->postTest('admin.settings.third-party.firebase-configuration.connection-test', [
            'push_notification_key' => $this->serviceAccountJson(),
        ]);

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', translate('The credentials work but a required API is not turned on for this project.'))
            ->assertJsonPath('checks.2.state', ConnectionTestOutcome::STATE_FAILED);
    }

    #[Test]
    public function a_firebase_service_account_google_rejects_fails_on_the_access_token_check(): void
    {
        Http::fake(['oauth2.googleapis.com/*' => Http::response(['error' => 'invalid_grant'], 400)]);

        $response = $this->postTest('admin.settings.third-party.firebase-configuration.connection-test', [
            'push_notification_key' => $this->serviceAccountJson(),
        ]);

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_PASSED)
            ->assertJsonPath('checks.1.state', ConnectionTestOutcome::STATE_FAILED)
            ->assertJsonPath('checks.2.state', ConnectionTestOutcome::STATE_NOT_CHECKED);
    }

    #[Test]
    public function json_that_is_not_a_service_account_fails_before_calling_google(): void
    {
        Http::fake();

        $response = $this->postTest('admin.settings.third-party.firebase-configuration.connection-test', [
            'push_notification_key' => json_encode(['project_id' => 'demo-project']),
        ]);

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_FAILED);
        Http::assertNothingSent();
    }

    #[Test]
    public function an_s3_bucket_that_accepts_an_upload_and_delete_passes(): void
    {
        $handler = new MockHandler([new Result([]), new Result([])]);
        $this->bindS3Handler(handler: $handler);

        $response = $this->postTest('admin.settings.third-party.storage-connection-settings.connection-test', $this->s3Input());

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('checks.3.state', ConnectionTestOutcome::STATE_PASSED)
            ->assertJsonPath('checks.4.state', ConnectionTestOutcome::STATE_PASSED);
        $this->assertSame(0, $handler->count());
    }

    #[Test]
    public function an_s3_bucket_that_does_not_exist_fails_on_the_bucket_check(): void
    {
        $this->bindS3Handler(handler: new MockHandler([
            new S3Exception('missing', new Command('PutObject'), ['code' => 'NoSuchBucket', 'response' => new PsrResponse(404)]),
        ]));

        $response = $this->postTest('admin.settings.third-party.storage-connection-settings.connection-test', $this->s3Input());

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('checks.1.state', ConnectionTestOutcome::STATE_PASSED)
            ->assertJsonPath('checks.2.state', ConnectionTestOutcome::STATE_FAILED);
    }

    #[Test]
    public function an_s3_key_that_cannot_delete_fails_on_the_delete_check(): void
    {
        $this->bindS3Handler(handler: new MockHandler([
            new Result([]),
            new S3Exception('denied', new Command('DeleteObject'), ['code' => 'AccessDenied', 'response' => new PsrResponse(403)]),
        ]));

        $response = $this->postTest('admin.settings.third-party.storage-connection-settings.connection-test', $this->s3Input());

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', translate('The credentials work but do not have the permission this feature needs.'))
            ->assertJsonPath('checks.3.state', ConnectionTestOutcome::STATE_PASSED)
            ->assertJsonPath('checks.4.state', ConnectionTestOutcome::STATE_FAILED);
    }

    #[Test]
    public function an_s3_endpoint_on_a_private_network_is_refused_before_connecting(): void
    {
        $handler = new MockHandler([]);
        $this->bindS3Handler(handler: $handler);

        $response = $this->postTest('admin.settings.third-party.storage-connection-settings.connection-test', ['s3_endpoint' => 'https://127.0.0.1:9000'] + $this->s3Input());

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_FAILED);
    }

    #[Test]
    public function saving_s3_credentials_checks_only_the_bucket_so_a_bucket_scoped_key_is_accepted(): void
    {
        $handler = new MockHandler([new Result([])]);
        $this->bindS3Handler(handler: $handler);

        $response = $this->actingAs($this->masterAdmin(), 'admin')
            ->withSession(['local' => 'en'])
            ->postJson(route('admin.settings.third-party.storage-connection-settings.s3-credential'), $this->s3Input() + ['s3_url' => 'https://bucket.example.test']);

        $response->assertOk()->assertJsonPath('status', 1);
        $this->assertSame('HeadBucket', $handler->getLastCommand()->getName());
    }

    #[Test]
    public function a_maps_server_key_that_reaches_all_three_apis_passes(): void
    {
        Http::fake([
            'maps.googleapis.com/*' => Http::response(['status' => 'OK', 'results' => []]),
            'places.googleapis.com/*' => Http::response(['suggestions' => []]),
            'routes.googleapis.com/*' => Http::response([['originIndex' => 0, 'destinationIndex' => 0]]),
        ]);

        $response = $this->postTest('admin.settings.third-party.map-api.connection-test', ['map_api_key_server' => self::SECRET]);

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(3, 'checks');
        Http::assertSentCount(3);
    }

    #[Test]
    public function an_invalid_maps_key_stops_after_the_first_api(): void
    {
        Http::fake(['maps.googleapis.com/*' => Http::response(['status' => 'REQUEST_DENIED', 'error_message' => 'The provided API key is invalid.'])]);

        $response = $this->postTest('admin.settings.third-party.map-api.connection-test', ['map_api_key_server' => self::SECRET]);

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', translate('The credentials were rejected. Check them and try again.'))
            ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_FAILED)
            ->assertJsonPath('checks.1.state', ConnectionTestOutcome::STATE_NOT_CHECKED);
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
        Http::assertSentCount(1);
    }

    #[Test]
    public function a_maps_key_without_the_places_api_reports_which_api_is_off(): void
    {
        Http::fake([
            'maps.googleapis.com/*' => Http::response(['status' => 'OK', 'results' => []]),
            'places.googleapis.com/*' => Http::response(['error' => ['code' => 403, 'message' => 'Places API (New) has not been used in project 1 before or it is disabled.', 'status' => 'PERMISSION_DENIED', 'details' => [['reason' => 'SERVICE_DISABLED']]]], 403),
            'routes.googleapis.com/*' => Http::response([['originIndex' => 0]]),
        ]);

        $response = $this->postTest('admin.settings.third-party.map-api.connection-test', ['map_api_key_server' => self::SECRET]);

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', translate('The credentials work but a required API is not turned on for this project.'))
            ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_PASSED)
            ->assertJsonPath('checks.1.state', ConnectionTestOutcome::STATE_FAILED)
            ->assertJsonPath('checks.2.state', ConnectionTestOutcome::STATE_PASSED);
    }

    #[Test]
    public function a_browser_restricted_maps_key_is_reported_as_restricted(): void
    {
        Http::fake(['maps.googleapis.com/*' => Http::response(['status' => 'REQUEST_DENIED', 'error_message' => 'API keys with referer restrictions cannot be used with this API.'])]);

        $response = $this->postTest('admin.settings.third-party.map-api.connection-test', ['map_api_key_server' => self::SECRET]);

        $response->assertOk()
            ->assertJsonPath('message', translate('This key is limited to websites, so the server cannot use it. Use a key without website restrictions.'));
    }

    #[Test]
    public function an_openai_key_left_blank_is_refused_without_calling_the_provider_even_when_a_key_is_saved(): void
    {
        $this->storeAiCredentials(apiKey: self::SECRET, organizationId: 'org-saved');
        Http::fake();

        $response = $this->postTest('admin.settings.third-party.ai-setting.connection-test', ['api_key' => '', 'organization_id' => '']);

        $response->assertStatus(422)
            ->assertJsonPath('errors.0.error_code', 'api_key')
            ->assertJsonPath('errors.0.message', translate('Enter the API key to test the connection'));
        Http::assertNothingSent();
    }

    #[Test]
    public function an_openai_organization_left_blank_is_not_filled_from_the_saved_one(): void
    {
        $this->storeAiCredentials(apiKey: 'saved-key', organizationId: 'org-saved');
        Http::fake(['api.openai.com/*' => Http::response(['id' => 'gpt-4o'])]);

        $this->postTest('admin.settings.third-party.ai-setting.connection-test', ['api_key' => self::SECRET, 'organization_id' => ''])
            ->assertOk()
            ->assertJsonPath('status', 'success');
        Http::assertSent(fn ($request): bool => $request->hasHeader('Authorization', 'Bearer '.self::SECRET)
            && ! $request->hasHeader('OpenAI-Organization', 'org-saved'));
    }

    #[Test]
    public function every_configuration_test_with_its_required_input_left_empty_is_refused_without_calling_a_provider(): void
    {
        config(['get_payment_publish_status' => 0]);
        Http::fake();
        $this->withoutMiddleware(ThrottleRequests::class);

        foreach ($this->emptyInputCases() as $case => [$route, $parameters, $input, $field]) {
            $response = $this->postTest($route, $input, $parameters);

            $this->assertSame(422, $response->getStatusCode(), "{$case} was not refused");
            $this->assertSame($field, $response->json('errors.0.error_code'), "{$case} named the wrong field");
            $this->assertNotEmpty($response->json('errors.0.message'), "{$case} gave no message");
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function an_openai_test_with_no_key_typed_or_saved_is_refused_without_calling_openai(): void
    {
        $service = app(AISettingService::class);
        $setting = $service->findBy(params: []) ?? $service->create(data: []);
        $service->update(id: $setting->id, data: ['api_key' => null, 'organization_id' => null]);
        Http::fake();

        $response = $this->postTest('admin.settings.third-party.ai-setting.connection-test', ['api_key' => '', 'organization_id' => '']);

        $response->assertStatus(422)->assertJsonPath('errors.0.error_code', 'api_key');
        Http::assertNothingSent();
    }

    #[Test]
    public function an_openai_key_openai_rejects_fails_on_the_key_check(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['code' => 'invalid_api_key', 'message' => 'Incorrect API key provided']], 401)]);

        $response = $this->postTest('admin.settings.third-party.ai-setting.connection-test', ['api_key' => self::SECRET, 'organization_id' => 'org-1']);

        $response->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_FAILED)
            ->assertJsonPath('checks.1.state', ConnectionTestOutcome::STATE_NOT_CHECKED);
        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
    }

    #[Test]
    public function an_openai_organization_that_does_not_match_the_key_fails_on_the_organization_check(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['code' => null, 'message' => 'OpenAI-Organization header should match organization for API key']], 401)]);

        $response = $this->postTest('admin.settings.third-party.ai-setting.connection-test', ['api_key' => self::SECRET, 'organization_id' => 'org-wrong']);

        $response->assertOk()
            ->assertJsonPath('checks.0.state', ConnectionTestOutcome::STATE_PASSED)
            ->assertJsonPath('checks.1.state', ConnectionTestOutcome::STATE_FAILED);
    }

    private function emptyInputCases(): array
    {
        $socialRoute = 'admin.settings.third-party.social-login.connection-test';

        return [
            'recaptcha' => ['admin.settings.third-party.recaptcha.connection-test', [], ['secret_key' => ''], 'secret_key'],
            'mail' => ['admin.settings.third-party.mail.connection-test', [], ['host' => ''] + $this->smtpInput(), 'host'],
            'mail password' => ['admin.settings.third-party.mail.connection-test', [], ['password' => ''] + $this->smtpInput(), 'password'],
            'firebase' => ['admin.settings.third-party.firebase-configuration.connection-test', [], ['push_notification_key' => ''], 'push_notification_key'],
            'firebase otp' => ['admin.settings.third-party.firebase-configuration.otp-connection-test', [], ['web_api_key' => ''], 'web_api_key'],
            'storage' => ['admin.settings.third-party.storage-connection-settings.connection-test', [], ['s3_secret' => ''] + $this->s3Input(), 's3_secret'],
            'map api' => ['admin.settings.third-party.map-api.connection-test', [], ['map_api_key_server' => ''], 'map_api_key_server'],
            'erp webhook' => ['admin.settings.third-party.erp.connection-test', [], ['webhook_url' => ''], 'webhook_url'],
            'ai' => ['admin.settings.third-party.ai-setting.connection-test', [], ['api_key' => '', 'organization_id' => ''], 'api_key'],
            'payment gateway' => ['admin.settings.third-party.payment-method.connection-test', [], ['gateway' => 'stripe', 'mode' => 'test', 'api_key' => '', 'published_key' => ''], 'api_key'],
            'sms gateway' => ['admin.settings.third-party.sms-module.connection-test', [], ['gateway' => 'twilio', 'sid' => '', 'token' => '', 'messaging_service_sid' => ''], 'sid'],
            'google login' => [$socialRoute, ['service' => 'google'], ['client_id' => '', 'client_secret' => ''], 'client_id'],
            'facebook login' => [$socialRoute, ['service' => 'facebook'], ['client_id' => 'app', 'client_secret' => ''], 'client_secret'],
            'apple login' => [$socialRoute, ['service' => 'apple'], ['client_id' => 'com.example.web', 'team_id' => 'TEAM123', 'key_id' => 'KEY123', 'redirect_url' => 'https://shop.example.test/apple/callback'], 'service_file'],
        ];
    }

    private function smtpInput(): array
    {
        return [
            'host' => self::PUBLIC_HOST,
            'port' => 587,
            'encryption' => 'tls',
            'username' => 'mailer@example.test',
            'password' => self::SECRET,
        ];
    }

    private function s3Input(): array
    {
        return [
            's3_key' => 'AKIAEXAMPLE',
            's3_secret' => self::SECRET,
            's3_region' => 'us-east-1',
            's3_bucket' => 'connection-test-bucket',
        ];
    }

    private function bindSmtpTransport(EsmtpTransport $transport): void
    {
        $this->app->instance(MailService::class, new class($transport) extends MailService
        {
            public function __construct(private readonly EsmtpTransport $transport) {}

            protected function createSmtpTransport(string $host, string $address, int $port): EsmtpTransport
            {
                return $this->transport;
            }
        });
    }

    private function bindS3Handler(MockHandler $handler): void
    {
        $this->app->instance(StorageConnectionService::class, new class($handler) extends StorageConnectionService
        {
            public function __construct(private readonly MockHandler $handler) {}

            protected function createS3Client(array $config): S3Client
            {
                return new S3Client(['handler' => $this->handler] + $config);
            }
        });
    }

    private function storeAiCredentials(string $apiKey, string $organizationId): void
    {
        $service = app(AISettingService::class);
        $setting = $service->findBy(params: []) ?? $service->create(data: []);
        $service->update(id: $setting->id, data: ['api_key' => $apiKey, 'organization_id' => $organizationId]);
    }

    private function serviceAccountJson(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $privateKey);

        return json_encode([
            'type' => 'service_account',
            'project_id' => 'demo-project',
            'client_email' => 'firebase-adminsdk@demo-project.iam.gserviceaccount.com',
            'private_key' => $privateKey,
        ]);
    }
}

<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\AI\app\Http\Requests\AISettingRequest;
use Modules\AI\app\Services\New\AISettingService;
use Modules\Courier\app\Exceptions\CourierException;
use Modules\Courier\app\Http\Requests\SaveCourierProviderRequest;
use Modules\Courier\app\Models\CourierProviderSetting;
use Modules\Courier\app\Services\New\ProviderRegistry;
use Modules\Courier\app\Support\PublicUrlGuard;
use Modules\Courier\CourierProviders\LeopardsProvider;
use Modules\Courier\CourierProviders\PathaoNepalProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ProviderSecretsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PROVIDER = 'pathao_nepal';

    private string $secret;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        if (! addon_published_status('Courier')) {
            $this->markTestSkipped('Courier addon is not published.');
        }

        $this->secret = Str::random(40);

        CourierProviderSetting::query()->where('provider', self::PROVIDER)->forOwner(app(ProviderRegistry::class)->owner())->delete();
        CourierProviderSetting::query()->create([
            ...$this->ownerColumns(),
            'provider' => self::PROVIDER,
            'is_active' => true,
            'credentials' => $this->storedCredentials(),
            'settings' => ['environment' => 'sandbox', 'country' => 'NP'],
        ]);
    }

    public function test_catalog_json_contains_no_stored_secret(): void
    {
        $catalog = app(ProviderRegistry::class)->catalog();

        $this->assertStringNotContainsString($this->secret, json_encode($catalog));

        $entry = collect($catalog)->firstWhere('id', self::PROVIDER);
        $this->assertContains('client_secret', $entry['saved_secrets']);
        $this->assertSame('client-id-visible', $entry['credentials']['client_id']);
        $this->assertSame('', $entry['credentials']['client_secret']);
        $this->assertSame('', $entry['credentials']['password']);
    }

    public function test_setup_screen_html_contains_no_stored_secret(): void
    {
        $entry = collect(app(ProviderRegistry::class)->catalog())->firstWhere('id', self::PROVIDER);

        $html = view('courier::admin.config._setup-offcanvas', [
            'provider' => $entry,
            'activeBusinessModule' => 'retail',
        ])->render();

        $this->assertStringNotContainsString($this->secret, $html);
        $this->assertStringContainsString('••••••', $html);
        $this->assertStringContainsString(translate('Saved — leave blank to keep'), $html);
    }

    public function test_a_blank_secret_from_the_seller_app_keeps_the_stored_one(): void
    {
        $request = $this->resolveRequest(['credentials' => [...$this->submittedCredentials(), 'client_secret' => '', 'password' => '']], uri: '/api/v6/seller/courier/config');

        $this->assertSame($this->secret, $request->validated()['credentials']['client_secret']);
        $this->assertSame($this->secret, $request->validated()['credentials']['password']);
    }

    public function test_new_secret_replaces_the_stored_one(): void
    {
        $request = $this->resolveRequest(['credentials' => [...$this->submittedCredentials(), 'client_secret' => 'replacement']]);

        $this->assertSame('replacement', $request->validated()['credentials']['client_secret']);
    }

    public function test_webhook_warning_flag_follows_the_webhook_secret(): void
    {
        $entry = collect(app(ProviderRegistry::class)->catalog())->firstWhere('id', self::PROVIDER);
        $this->assertTrue($entry['webhook_secret_missing']);

        CourierProviderSetting::query()->forOwner(app(ProviderRegistry::class)->owner())->where('provider', self::PROVIDER)
            ->first()->update(['credentials' => [...$this->storedCredentials(), 'webhook_secret' => Str::random(20)]]);

        $entry = collect(app(ProviderRegistry::class)->catalog())->firstWhere('id', self::PROVIDER);
        $this->assertFalse($entry['webhook_secret_missing']);
    }

    #[DataProvider('unsafeUrls')]
    public function test_unsafe_base_url_is_rejected_with_422(string $url): void
    {
        $this->expectException(ValidationException::class);

        $this->resolveRequest(['credentials' => [...$this->submittedCredentials(), 'live_base_url' => $url]]);
    }

    public static function unsafeUrls(): array
    {
        return [
            'http scheme' => ['http://8.8.8.8'],
            'loopback' => ['https://127.0.0.1'],
            'link local metadata' => ['https://169.254.169.254/latest'],
            'private 10' => ['https://10.0.0.5'],
            'private 192' => ['https://192.168.1.10'],
            'ipv6 loopback' => ['https://[::1]'],
            'ipv6 unique local' => ['https://[fd00::1]'],
            'ipv6 link local' => ['https://[fe80::1]'],
            'mapped loopback' => ['https://[::ffff:127.0.0.1]'],
            'userinfo' => ['https://user:pass@8.8.8.8'],
            'localhost' => ['https://localhost'],
        ];
    }

    public function test_public_https_base_url_is_accepted(): void
    {
        $request = $this->resolveRequest(['credentials' => [...$this->submittedCredentials(), 'live_base_url' => 'https://8.8.8.8']]);

        $this->assertSame('https://8.8.8.8', $request->validated()['credentials']['live_base_url']);
        $this->assertTrue(PublicUrlGuard::isSafe(url: 'https://8.8.8.8/api'));
    }

    public function test_provider_rechecks_the_base_url_before_a_request(): void
    {
        $nepal = new PathaoNepalProvider;
        $nepal->setCredentials(['live_base_url' => 'https://169.254.169.254']);
        $nepal->setEnvironment('live');

        $this->expectException(CourierException::class);
        $this->invokeBaseUrl($nepal);
    }

    public function test_provider_accepts_a_public_base_url_and_the_defaults(): void
    {
        $nepal = new PathaoNepalProvider;
        $nepal->setCredentials(['live_base_url' => 'https://8.8.8.8']);
        $nepal->setEnvironment('live');
        $this->assertSame('https://8.8.8.8', $this->invokeBaseUrl($nepal));

        $default = new PathaoNepalProvider;
        $default->setCredentials([]);
        $default->setEnvironment('live');
        $this->assertStringStartsWith('https://', $this->invokeBaseUrl($default));

        $leopards = new LeopardsProvider;
        $leopards->setCredentials(['staging_base_url' => 'https://10.1.1.1']);
        $leopards->setEnvironment('sandbox');
        $this->expectException(CourierException::class);
        $this->invokeBaseUrl($leopards);
    }

    #[DataProvider('deniedAddresses')]
    public function test_guard_denies_special_use_ranges(string $address): void
    {
        $this->assertFalse(PublicUrlGuard::isPublicAddress(address: $address));
    }

    public static function deniedAddresses(): array
    {
        return [
            'alibaba metadata' => ['100.100.100.200'],
            'cgnat start' => ['100.64.0.1'],
            'benchmark' => ['198.18.0.1'],
            'this network' => ['0.1.2.3'],
            'ietf protocol' => ['192.0.0.8'],
            'test-net-1' => ['192.0.2.9'],
            'test-net-2' => ['198.51.100.9'],
            'test-net-3' => ['203.0.113.9'],
            'multicast' => ['224.0.0.1'],
            'reserved' => ['240.0.0.1'],
            'unspecified v6' => ['::'],
            'loopback v6' => ['::1'],
            'nat64' => ['64:ff9b::808:808'],
            '6to4' => ['2002:808:808::1'],
            'unique local' => ['fc00::1'],
            'link local v6' => ['fe80::1'],
            'mapped metadata hex' => ['::ffff:a9fe:a9fe'],
            'mapped loopback dotted' => ['::ffff:127.0.0.1'],
        ];
    }

    #[DataProvider('allowedAddresses')]
    public function test_guard_allows_public_addresses(string $address): void
    {
        $this->assertTrue(PublicUrlGuard::isPublicAddress(address: $address));
    }

    public static function allowedAddresses(): array
    {
        return [
            'google dns' => ['8.8.8.8'],
            'just outside cgnat' => ['100.128.0.1'],
            'just outside benchmark' => ['198.20.0.1'],
            'public v6' => ['2606:4700:4700::1111'],
            'mapped public' => ['::ffff:808:808'],
        ];
    }

    public function test_custom_host_request_is_pinned_and_redirect_is_not_followed(): void
    {
        Http::fake([
            '*' => Http::response('metadata-body-secret', 302, ['Location' => 'http://169.254.169.254/latest/meta-data']),
        ]);

        $nepal = new LeopardsProvider;
        $nepal->setCredentials(['staging_base_url' => 'https://8.8.8.8']);
        $nepal->setEnvironment('sandbox');

        $response = (new \ReflectionMethod($nepal, 'http'))->invoke($nepal)->get('/orders');

        $this->assertSame(302, $response->status());
        Http::assertSentCount(1);
        Http::assertSent(static fn ($request): bool => $request->url() === 'https://8.8.8.8/orders');

        try {
            (new \ReflectionMethod($nepal, 'failFromResponse'))->invoke($nepal, $response);
            $this->fail('A non-2xx response must raise.');
        } catch (CourierException $exception) {
            $this->assertStringNotContainsString('metadata-body-secret', $exception->getMessage());
        }
    }

    public function test_token_request_on_a_custom_host_does_not_follow_redirects(): void
    {
        Http::fake([
            '*' => Http::response('token-redirect-body', 307, ['Location' => 'http://169.254.169.254/latest']),
        ]);

        $nepal = new PathaoNepalProvider;
        $nepal->setCredentials(['live_base_url' => 'https://8.8.8.8', 'client_id' => 'id', 'client_secret' => Str::random(20)]);
        $nepal->setEnvironment('live');

        try {
            (new \ReflectionMethod($nepal, 'token'))->invoke($nepal);
            $this->fail('A redirect on the token endpoint must raise.');
        } catch (CourierException $exception) {
            $this->assertStringNotContainsString('token-redirect-body', $exception->getMessage());
        }

        Http::assertSentCount(1);
        Http::assertSent(static fn ($request): bool => str_starts_with($request->url(), 'https://8.8.8.8/'));
    }

    public function test_custom_host_options_pin_the_vetted_address_and_disable_redirects(): void
    {
        $nepal = new PathaoNepalProvider;
        $nepal->setCredentials(['live_base_url' => 'https://8.8.8.8']);
        $nepal->setEnvironment('live');

        $options = (new \ReflectionMethod($nepal, 'pinnedHostOptions'))->invoke($nepal);

        $this->assertFalse($options['allow_redirects']);
        $this->assertSame(['8.8.8.8:443:8.8.8.8'], $options['curl'][CURLOPT_RESOLVE]);
    }

    public function test_default_host_keeps_provider_error_detail_and_default_redirects(): void
    {
        $default = new PathaoNepalProvider;
        $default->setCredentials([]);
        $default->setEnvironment('live');

        $response = Http::fake(['*' => Http::response(['message' => 'Invalid store'], 422)])
            ->baseUrl('https://example.test')->get('/x');

        try {
            (new \ReflectionMethod($default, 'failFromResponse'))->invoke($default, $response);
            $this->fail('A non-2xx response must raise.');
        } catch (CourierException $exception) {
            $this->assertSame('Invalid store', $exception->getMessage());
        }
    }

    public function test_ai_settings_html_contains_no_stored_secret(): void
    {
        if (! addon_published_status('AI')) {
            $this->markTestSkipped('AI addon is not published.');
        }

        $service = app(AISettingService::class);
        $configuration = $service->findBy(params: []) ?? $service->create(data: []);
        $service->update(id: $configuration->id, data: ['api_key' => $this->secret, 'organization_id' => 'org-'.$this->secret]);

        $source = file_get_contents(base_path('Modules/AI/resources/views/admin-views/ai-setting/index.blade.php'));
        $source = preg_replace('/^@extends\\(.*\\)\\R/m', '', $source);
        $html = Blade::render($source."\n@yield('content')", ['AiSetting' => $service->findBy(params: [])]);

        $this->assertStringNotContainsString($this->secret, $html);
        $this->assertStringContainsString('••••••', $html);
    }

    public function test_ai_request_without_new_values_uses_the_stored_ones(): void
    {
        if (! addon_published_status('AI')) {
            $this->markTestSkipped('AI addon is not published.');
        }

        $service = app(AISettingService::class);
        $configuration = $service->findBy(params: []) ?? $service->create(data: []);
        $service->update(id: $configuration->id, data: ['api_key' => $this->secret, 'organization_id' => 'org-x']);

        $request = AISettingRequest::create('/admin/ai/settings', 'POST', ['api_key' => '', 'organization_id' => '', 'status' => 1]);
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->validateResolved();

        $this->assertSame($this->secret, $request->validated()['api_key']);
    }

    private function invokeBaseUrl(object $provider): string
    {
        $method = new \ReflectionMethod($provider, 'baseUrl');

        return $method->invoke($provider);
    }

    private function resolveRequest(array $input, string $uri = '/admin/settings/courier'): SaveCourierProviderRequest
    {
        $request = SaveCourierProviderRequest::create($uri, 'PUT', [
            'provider' => self::PROVIDER,
            'is_enabled' => 1,
            'environment' => 'sandbox',
            'country' => 'NP',
            ...$input,
        ]);
        $request->setContainer(app())->setRedirector(app('redirect'));
        $request->validateResolved();

        return $request;
    }

    private function submittedCredentials(): array
    {
        return [
            'client_id' => 'client-id-visible',
            'client_secret' => 'x-secret',
            'username' => 'merchant@example.com',
            'password' => 'x-password',
        ];
    }

    private function storedCredentials(): array
    {
        return [
            'client_id' => 'client-id-visible',
            'client_secret' => $this->secret,
            'username' => 'merchant@example.com',
            'password' => $this->secret,
        ];
    }

    private function ownerColumns(): array
    {
        $owner = app(ProviderRegistry::class)->owner();

        return ['owner_type' => $owner->type, 'owner_id' => $owner->id, 'business_module' => $owner->businessModule];
    }
}

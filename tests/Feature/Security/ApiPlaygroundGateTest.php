<?php

namespace Tests\Feature\Security;

use App\Models\Admin;
use App\Services\New\AdminRoleService;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Modules\ApiPlayground\app\Providers\RouteServiceProvider;
use Modules\ApiPlayground\app\Services\ExampleStore;
use Tests\TestCase;

class ApiPlaygroundGateTest extends TestCase
{
    private function registerPlaygroundRoutes(array $environments, bool $flag): void
    {
        config(['apiplayground.enabled_envs' => $environments, 'apiplayground.enabled' => $flag]);
        (new RouteServiceProvider($this->app))->map();
        $this->app['router']->getRoutes()->refreshNameLookups();
        $this->app['router']->getRoutes()->refreshActionLookups();
    }

    private function registeredUris(): array
    {
        return collect(Route::getRoutes()->getRoutes())->map(fn ($route) => $route->uri())->all();
    }

    public function test_routes_are_not_registered_in_production_even_with_the_flag_on(): void
    {
        $this->app['env'] = 'production';
        $this->registerPlaygroundRoutes(['local', 'staging'], true);

        $this->assertNotContains('api-playground', $this->registeredUris());
        $this->assertNotContains('api/playground-demo/ping', $this->registeredUris());
    }

    public function test_routes_are_not_registered_when_the_flag_is_off(): void
    {
        $this->app['env'] = 'local';
        $this->registerPlaygroundRoutes(['local', 'staging'], false);

        $this->assertNotContains('api-playground', $this->registeredUris());
        $this->assertNotContains('api/playground-demo/ping', $this->registeredUris());
    }

    public function test_anonymous_requests_are_refused_when_enabled(): void
    {
        $this->app['env'] = 'local';
        $this->registerPlaygroundRoutes(['local'], true);

        $this->get('/api-playground')->assertRedirect();
        $this->getJson('/api/playground-demo/ping')->assertUnauthorized();
        $this->withSession(['_token' => 'csrf'])->postJson('/api-playground/execute', ['_token' => 'csrf'])->assertUnauthorized();
    }

    public function test_admin_session_reaches_the_playground(): void
    {
        $this->app['env'] = 'local';
        $this->registerPlaygroundRoutes(['local'], true);
        $admin = (new Admin)->forceFill(['id' => 1, 'status' => 1, 'admin_role_id' => AdminRoleService::SUPER_ADMIN_ROLE_ID]);

        $this->actingAs($admin, 'admin')->getJson('/api/playground-demo/ping')->assertOk();
    }

    public function test_stored_examples_never_keep_secrets(): void
    {
        Storage::fake('local');

        app(ExampleStore::class)->put('endpoint-one', [
            'status' => 200,
            'body' => [
                'token' => 'plain-token-value',
                'data' => ['password' => 'secret', 'Email' => 'a@b.test', 'items' => [['phone' => '123', 'name' => 'kept']]],
            ],
            'request' => ['headers' => ['Authorization' => 'Bearer abc']],
        ]);

        $stored = Storage::disk('local')->get('api-playground/examples/endpoint-one.json');

        foreach (['plain-token-value', 'secret', 'a@b.test', '123', 'Bearer abc'] as $leak) {
            $this->assertStringNotContainsString($leak, $stored);
        }
        $this->assertStringContainsString('kept', $stored);
    }

    public function test_employee_admins_are_forbidden(): void
    {
        $this->app['env'] = 'local';
        $this->registerPlaygroundRoutes(['local'], true);
        $employee = (new Admin)->forceFill(['id' => 2, 'status' => 1, 'admin_role_id' => 2]);

        $this->actingAs($employee, 'admin')->getJson('/api/playground-demo/ping')->assertForbidden();
    }

    public function test_keys_containing_sensitive_fragments_are_redacted(): void
    {
        Storage::fake('local');

        app(ExampleStore::class)->put('endpoint-two', [
            'status' => 200,
            'headers' => ['set-cookie' => 'session=abc123', 'x-api-key' => 'key-value-1'],
            'body' => ['new_access_token' => 'tok-1', 'client_secret' => 'sec-1', 'otp_code' => '4821', 'email_or_phone' => 'who@x.test', 'name' => 'kept'],
            'request' => ['method' => 'GET', 'url' => '/api/v6/auth?name=kept&reset_token=abc9&email=a@b.test'],
        ]);

        $stored = Storage::disk('local')->get('api-playground/examples/endpoint-two.json');

        foreach (['session=abc123', 'key-value-1', 'tok-1', 'sec-1', '4821', 'who@x.test', 'abc9', 'a@b.test'] as $leak) {
            $this->assertStringNotContainsString($leak, $stored);
        }
        $this->assertStringContainsString('/api/v6/auth?name=kept', $stored);
    }

    public function test_non_json_body_with_sensitive_key_is_replaced(): void
    {
        Storage::fake('local');

        app(ExampleStore::class)->put('endpoint-three', ['body' => '<p>password=hunter2</p>']);

        $stored = Storage::disk('local')->get('api-playground/examples/endpoint-three.json');

        $this->assertStringContainsString('[redacted body]', $stored);
        $this->assertStringNotContainsString('hunter2', $stored);
    }

    public function test_redact_command_reports_by_default_and_rewrites_with_fix(): void
    {
        Storage::fake('local');
        $path = 'api-playground/examples/legacy.json';
        Storage::disk('local')->put($path, json_encode(['body' => ['token' => 'leaked-value']]));

        $this->artisan('api-playground:redact-examples')->assertSuccessful();
        $this->assertStringContainsString('leaked-value', Storage::disk('local')->get($path));

        $this->artisan('api-playground:redact-examples', ['--fix' => true])->assertSuccessful();
        $this->assertStringNotContainsString('leaked-value', Storage::disk('local')->get($path));
    }
}

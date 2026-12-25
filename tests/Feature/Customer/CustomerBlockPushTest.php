<?php

namespace Tests\Feature\Customer;

use App\Models\Admin;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Api\Support\ApiTestData;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CustomerBlockPushTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PUSH_CLIENT_EMAIL = 'customer-block-push@example.com';

    private const APP_TOKEN = 'customer-block-app-device-token';

    private const WEB_TOKEN = 'customer-block-web-device-token';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::forget(key: 'web-config:value:push_notification_key');
        RequestMemo::remember(key: 'web-config:value:push_notification_key', resolver: fn () => [
            'project_id' => 'customer-block-push',
            'client_email' => self::PUSH_CLIENT_EMAIL,
            'private_key' => 'unused-because-the-access-token-is-cached',
        ]);
        Cache::put('fcm_access_token_'.md5(self::PUSH_CLIENT_EMAIL), 'customer-block-access-token', 600);
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'projects/customer-block-push/messages/1'], 200)]);
        Mail::fake();
    }

    public function test_blocking_a_customer_pushes_a_block_message_to_every_device_and_revokes_the_api_token(): void
    {
        $customer = $this->requireFixture(ApiTestData::customer(), 'customer');
        $customer->forceFill(['is_active' => 1, 'cm_firebase_token' => self::APP_TOKEN, 'cm_firebase_token_web' => self::WEB_TOKEN])->save();
        $accessToken = $customer->createToken('LaravelAuthApp')->accessToken;

        $this->getJson('api/v6/customer/profile', ['Authorization' => 'Bearer '.$accessToken])->assertOk();

        $this->actingAs(Admin::query()->findOrFail(1), 'admin')
            ->post(route('admin.people.customer.status-update'), ['id' => $customer->id, 'is_active' => 0])
            ->assertOk();

        $blockPushes = Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'fcm.googleapis.com'))
            ->map(fn (array $exchange): array => $exchange[0]->data()['message'] ?? [])
            ->keyBy('token');

        $this->assertEqualsCanonicalizing([self::APP_TOKEN, self::WEB_TOKEN], $blockPushes->keys()->all());

        foreach ($blockPushes as $message) {
            $this->assertSame('block', $message['data']['type'] ?? null);
            $this->assertNotEmpty($message['notification']['title'] ?? null);
            $this->assertSame(1, $message['apns']['payload']['aps']['content-available'] ?? null);
        }

        $this->assertFalse(DB::table('oauth_access_tokens')->where('user_id', $customer->id)->exists());
        $this->app['auth']->forgetGuards();
        $this->getJson('api/v6/customer/profile', ['Authorization' => 'Bearer '.$accessToken])->assertUnauthorized();
    }

    public function test_unblocking_a_customer_sends_no_block_push(): void
    {
        $customer = $this->requireFixture(ApiTestData::customer(), 'customer');
        $customer->forceFill(['is_active' => 0, 'cm_firebase_token' => self::APP_TOKEN, 'cm_firebase_token_web' => null])->save();

        $this->actingAs(Admin::query()->findOrFail(1), 'admin')
            ->post(route('admin.people.customer.status-update'), ['id' => $customer->id, 'is_active' => 1])
            ->assertOk();

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'fcm.googleapis.com'));
    }

    public function test_a_customer_with_no_device_token_is_blocked_without_a_push(): void
    {
        $customer = $this->requireFixture(ApiTestData::customer(), 'customer');
        $customer->forceFill(['is_active' => 1, 'cm_firebase_token' => null, 'cm_firebase_token_web' => ''])->save();

        $this->actingAs(Admin::query()->findOrFail(1), 'admin')
            ->post(route('admin.people.customer.status-update'), ['id' => $customer->id, 'is_active' => 0])
            ->assertOk();

        $this->assertSame(0, (int) $customer->refresh()->is_active);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'fcm.googleapis.com'));
    }
}

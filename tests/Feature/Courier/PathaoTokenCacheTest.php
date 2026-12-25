<?php

namespace Tests\Feature\Courier;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Modules\Courier\CourierProviders\PathaoProvider;
use ReflectionMethod;
use Tests\TestCase;

class PathaoTokenCacheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! addon_published_status('Courier')) {
            $this->markTestSkipped('Courier addon is not published.');
        }

        Cache::flush();
    }

    public function test_a_401_forgets_the_cached_token_and_retries_once(): void
    {
        Http::fake([
            '*/aladdin/api/v1/issue-token' => Http::sequence()
                ->push(['access_token' => 'token-one', 'expires_in' => 3000], 200)
                ->push(['access_token' => 'token-two', 'expires_in' => 3000], 200),
            '*/aladdin/api/v1/orders/CONS-1/info' => Http::sequence()
                ->push([], 401)
                ->push(['data' => ['order_status' => 'pending', 'merchant_order_id' => 'order-1']], 200),
        ]);

        $result = $this->provider()->getOrderStatus('CONS-1');

        $this->assertSame('order-1', $result->hostOrderReference);
        Http::assertSentCount(4);

        $issueTokenCalls = 0;
        Http::assertSent(function ($request) use (&$issueTokenCalls) {
            if (str_contains($request->url(), 'issue-token')) {
                $issueTokenCalls++;
            }

            return true;
        });
        $this->assertSame(2, $issueTokenCalls);
    }

    public function test_a_rotated_secret_produces_a_new_cache_key(): void
    {
        Http::fake([
            '*/aladdin/api/v1/issue-token' => Http::sequence()
                ->push(['access_token' => 'token-one', 'expires_in' => 3000], 200)
                ->push(['access_token' => 'token-two', 'expires_in' => 3000], 200),
        ]);

        $this->assertSame('token-one', $this->invokeToken($this->provider()));
        $this->assertSame('token-two', $this->invokeToken($this->provider(clientSecret: 'rotated-secret')));
    }

    private function provider(string $clientSecret = 'secret'): PathaoProvider
    {
        $provider = new PathaoProvider;
        $provider->setEnvironment(PathaoProvider::ENVIRONMENT_SANDBOX);
        $provider->setCredentials([
            'client_id' => 'client-1',
            'client_secret' => $clientSecret,
            'username' => 'merchant@example.com',
            'password' => 'password',
        ]);

        return $provider;
    }

    private function invokeToken(PathaoProvider $provider): string
    {
        $method = new ReflectionMethod($provider, 'token');
        $method->setAccessible(true);

        return $method->invoke($provider);
    }
}

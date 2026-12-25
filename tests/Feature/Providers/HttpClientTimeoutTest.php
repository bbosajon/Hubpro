<?php

namespace Tests\Feature\Providers;

use App\Providers\AppServiceProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HttpClientTimeoutTest extends TestCase
{
    private const PROVIDER_URL = 'https://provider.test/verify';

    private array $sentOptions = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([
            self::PROVIDER_URL => function (Request $request, array $options) {
                $this->sentOptions = $options;

                return Http::response(['success' => true]);
            },
        ]);
    }

    public function test_post_without_explicit_timeout_sends_the_global_timeout_options(): void
    {
        Http::asForm()->post(self::PROVIDER_URL, ['response' => 'token']);

        $this->assertSame(AppServiceProvider::HTTP_TIMEOUT_SECONDS, $this->sentOptions['timeout']);
        $this->assertSame(AppServiceProvider::HTTP_CONNECT_TIMEOUT_SECONDS, $this->sentOptions['connect_timeout']);
    }

    public function test_get_without_explicit_timeout_sends_a_bounded_global_timeout(): void
    {
        Http::withHeaders(['Accept' => 'application/json'])->get(self::PROVIDER_URL);

        $this->assertGreaterThan(0, $this->sentOptions['timeout']);
        $this->assertGreaterThan(0, $this->sentOptions['connect_timeout']);
        $this->assertSame(AppServiceProvider::HTTP_TIMEOUT_SECONDS, $this->sentOptions['timeout']);
        $this->assertSame(AppServiceProvider::HTTP_CONNECT_TIMEOUT_SECONDS, $this->sentOptions['connect_timeout']);
    }

    public function test_explicit_timeout_replaces_the_global_timeout_and_keeps_the_global_connect_timeout(): void
    {
        $longerTimeout = AppServiceProvider::HTTP_TIMEOUT_SECONDS + 10;

        $response = Http::timeout($longerTimeout)->post(self::PROVIDER_URL);

        $this->assertTrue($response->json('success'));
        $this->assertSame($longerTimeout, $this->sentOptions['timeout']);
        $this->assertSame(AppServiceProvider::HTTP_CONNECT_TIMEOUT_SECONDS, $this->sentOptions['connect_timeout']);
    }
}

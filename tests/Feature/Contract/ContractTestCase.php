<?php

namespace Tests\Feature\Contract;

use App\Services\Cache\AppCache;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Contract\Concerns\AssertsJsonContract;
use Tests\TestCase;

abstract class ContractTestCase extends TestCase
{
    use AssertsJsonContract;
    use DatabaseTransactions;

    protected string $apiPrefix = 'api/v1';

    protected function setUp(): void
    {
        parent::setUp();
        RequestMemo::flush();
        AppCache::forgetAll();
        $this->bootActiveTheme();
    }

    protected function tearDown(): void
    {
        RequestMemo::flush();
        AppCache::forgetAll();
        parent::tearDown();
    }

    private function bootActiveTheme(): void
    {
        $theme = env('WEB_THEME') ?: 'default';
        $path = base_path('resources/themes/'.$theme);
        if (! defined('VIEW_FILE_NAMES') && is_file($path.'/file_names.php')) {
            define('VIEW_FILE_NAMES', include $path.'/file_names.php');
        }
        $this->app['view']->addLocation($path);
    }

    protected function apiGet(string $uri, array $headers = []): TestResponse
    {
        return $this->getJson($this->url($uri), $this->defaultHeaders($headers));
    }

    protected function apiPost(string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->postJson($this->url($uri), $data, $this->defaultHeaders($headers));
    }

    protected function url(string $uri): string
    {
        $uri = ltrim($uri, '/');

        return str_starts_with($uri, 'api/') ? $uri : "{$this->apiPrefix}/{$uri}";
    }

    private function defaultHeaders(array $headers): array
    {
        return array_merge([
            'Accept' => 'application/json',
            'X-localization' => 'en',
        ], $headers);
    }
}

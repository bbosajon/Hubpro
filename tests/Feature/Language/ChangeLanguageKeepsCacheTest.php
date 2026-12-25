<?php

namespace Tests\Feature\Language;

use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ChangeLanguageKeepsCacheTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SENTINEL_KEY = 'language-switch-sentinel';

    private const RATE_LIMIT_KEY = 'language-switch-rate-limit';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_switching_language_changes_session_locale_and_keeps_cache_and_rate_limits(): void
    {
        $admin = $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');
        $targetCode = $this->requireFixture(getActiveLanguageCodes()[0] ?? null, 'active language');

        Cache::put(self::SENTINEL_KEY, 'kept', 600);
        RateLimiter::hit(self::RATE_LIMIT_KEY, 600);

        $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'zz'])
            ->postJson(route('change-language'), ['language_code' => $targetCode])
            ->assertOk()
            ->assertSessionHas('local', $targetCode);

        $this->assertSame('kept', Cache::get(self::SENTINEL_KEY));
        $this->assertSame(1, RateLimiter::attempts(self::RATE_LIMIT_KEY));

        Cache::forget(self::SENTINEL_KEY);
        RateLimiter::clear(self::RATE_LIMIT_KEY);
    }
}

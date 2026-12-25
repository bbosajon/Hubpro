<?php

namespace Tests\Feature\Providers;

use App\Providers\AppServiceProvider;
use Illuminate\Database\Eloquent\Model;
use Tests\TestCase;

class LazyLoadingGuardTest extends TestCase
{
    protected function tearDown(): void
    {
        Model::preventLazyLoading(false);
        Model::handleLazyLoadingViolationUsing(null);
        Model::automaticallyEagerLoadRelationships();

        parent::tearDown();
    }

    private function applyGuard(string $environment, string $mode): void
    {
        config(['app.env' => $environment, 'app.lazy_loading_guard' => $mode]);

        (new AppServiceProvider($this->app))->registerLazyLoadingGuard();
    }

    public function test_guard_is_off_by_default(): void
    {
        $this->assertSame('off', config('app.lazy_loading_guard'));

        Model::automaticallyEagerLoadRelationships();

        $this->applyGuard(environment: 'local', mode: 'off');

        $this->assertFalse(Model::preventsLazyLoading());
        $this->assertTrue(Model::isAutomaticallyEagerLoadingRelationships());
    }

    public function test_guard_logs_by_default_in_local_and_stays_off_elsewhere(): void
    {
        $this->assertSame('log', $this->resolveDefaultGuardMode(environment: 'local'));
        $this->assertSame('off', $this->resolveDefaultGuardMode(environment: 'production'));
        $this->assertSame('off', $this->resolveDefaultGuardMode(environment: 'testing'));
    }

    private function resolveDefaultGuardMode(string $environment): string
    {
        $previous = [$_SERVER['APP_ENV'] ?? null, $_ENV['APP_ENV'] ?? null, $_SERVER['LAZY_LOADING_GUARD'] ?? null, $_ENV['LAZY_LOADING_GUARD'] ?? null, getenv('LAZY_LOADING_GUARD')];
        $_SERVER['APP_ENV'] = $_ENV['APP_ENV'] = $environment;
        unset($_SERVER['LAZY_LOADING_GUARD'], $_ENV['LAZY_LOADING_GUARD']);
        putenv('LAZY_LOADING_GUARD');

        try {
            return (require config_path('app.php'))['lazy_loading_guard'];
        } finally {
            [$_SERVER['APP_ENV'], $_ENV['APP_ENV']] = [$previous[0], $previous[1]];
            if ($previous[2] !== null) {
                $_SERVER['LAZY_LOADING_GUARD'] = $previous[2];
            }
            if ($previous[3] !== null) {
                $_ENV['LAZY_LOADING_GUARD'] = $previous[3];
            }
            if ($previous[4] !== false) {
                putenv('LAZY_LOADING_GUARD='.$previous[4]);
            }
        }
    }

    public function test_production_ignores_the_flag(): void
    {
        foreach (['log', 'throw'] as $mode) {
            Model::automaticallyEagerLoadRelationships();

            $this->applyGuard(environment: 'production', mode: $mode);

            $this->assertFalse(Model::preventsLazyLoading());
            $this->assertTrue(Model::isAutomaticallyEagerLoadingRelationships());
        }
    }

    public function test_non_production_enables_prevention_and_disables_automatic_eager_loading(): void
    {
        foreach (['log', 'throw'] as $mode) {
            Model::automaticallyEagerLoadRelationships();

            $this->applyGuard(environment: 'local', mode: $mode);

            $this->assertTrue(Model::preventsLazyLoading());
            $this->assertFalse(Model::isAutomaticallyEagerLoadingRelationships());
        }
    }
}

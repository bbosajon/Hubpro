<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Builder\app\Services\StorefrontContext;

class BuilderBindingServiceProvider extends ServiceProvider
{
    public const HOST_BINDINGS_CONFIG = 'builder-host-bindings';

    public const DEFAULT_BINDINGS_FILE = 'Modules/Builder/config/contract-defaults.php';

    public function register(): void
    {
        $this->app->scoped(StorefrontContext::class);

        foreach ((array) config(self::HOST_BINDINGS_CONFIG, []) as $contract => $adapter) {
            $this->app->bind($contract, $adapter);
        }

        $defaultBindingsFile = base_path(self::DEFAULT_BINDINGS_FILE);

        foreach (is_file($defaultBindingsFile) ? require $defaultBindingsFile : [] as $contract => $default) {
            $this->app->bindIf($contract, $default);
        }
    }
}

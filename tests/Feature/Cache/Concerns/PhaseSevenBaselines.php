<?php

namespace Tests\Feature\Cache\Concerns;

use App\Services\Cache\AppCache;
use Closure;
use Illuminate\Support\Facades\File;

trait PhaseSevenBaselines
{
    private function phaseSevenBaseline(string $name, Closure $capture): array
    {
        $path = base_path('docs/audits/full-application-audit/implementation-plan/baselines/phase-7/'.$name.'.json');

        if (getenv('RECORD_BASELINES') === '1') {
            File::ensureDirectoryExists(dirname($path));
            File::put($path, json_encode($capture(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).PHP_EOL);

            AppCache::forgetAll();
        }

        return json_decode(File::get($path), true);
    }
}

<?php

namespace Tests\Feature\Installation;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class WebRequestConfigCacheTest extends TestCase
{
    private const WEB_CODE_DIRECTORIES = ['app/Http', 'app/Services', 'app/Traits'];

    public function test_no_web_code_caches_the_configuration_inside_a_request(): void
    {
        $directories = array_merge(
            array_map(base_path(...), self::WEB_CODE_DIRECTORIES),
            glob(base_path('Modules/*/app/Http'), GLOB_ONLYDIR) ?: [],
        );
        $offenders = [];

        foreach ($directories as $directory) {
            foreach (File::allFiles($directory) as $file) {
                if (preg_match("/Artisan::call\(\s*['\"]config:cache['\"]/", $file->getContents())) {
                    $offenders[] = str_replace(base_path().'/', '', $file->getPathname());
                }
            }
        }

        $this->assertSame([], $offenders, 'config:cache boots a second application and swaps app(), so the page renders a CSRF token from an empty session and the next POST answers 419.');
    }
}

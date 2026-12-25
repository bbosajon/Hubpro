<?php

namespace Tests\Feature\Translation;

use App\Services\New\Language\LanguageService;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class SystemKeySyncTest extends TestCase
{
    private string $probeViewPath;

    private array $languageFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (glob(base_path('resources/lang/*/*.php')) ?: [] as $path) {
            $this->languageFiles[$path] = (string) file_get_contents($path);
        }

        $this->probeViewPath = resource_path('views/language-sync-probe-'.uniqid().'.blade.php');
    }

    protected function tearDown(): void
    {
        File::delete($this->probeViewPath);

        foreach (glob(base_path('resources/lang/*/*.php')) ?: [] as $path) {
            if (! array_key_exists($path, $this->languageFiles)) {
                File::delete($path);
            }
        }

        foreach ($this->languageFiles as $path => $contents) {
            file_put_contents($path, $contents);
        }

        parent::tearDown();
    }

    public function test_a_key_used_only_in_code_reaches_the_base_file_and_every_language(): void
    {
        $key = 'Key used only in code '.uniqid();
        File::put($this->probeViewPath, "{{ translate('{$key}') }}\n");
        $translatedBefore = $this->translatedCounts();

        $summary = app(LanguageService::class)->syncSystemKeys();

        $this->assertGreaterThanOrEqual(1, $summary['added_to_base']);
        $this->assertArrayHasKey($key, include getBaseLanguageMessagesPath());

        foreach ($this->languageCodes() as $code) {
            $this->assertArrayHasKey($key, include base_path("resources/lang/{$code}/new-messages.php"), "{$code} is missing the synced key");
        }

        $this->assertSame($translatedBefore, $this->translatedCounts());
    }

    private function languageCodes(): array
    {
        $codes = [];

        foreach (glob(base_path('resources/lang/*/messages.php')) ?: [] as $path) {
            $code = basename(dirname($path));

            if ($code !== LanguageService::BASE_LANGUAGE_DIRECTORY) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    private function translatedCounts(): array
    {
        $counts = [];

        foreach ($this->languageCodes() as $code) {
            $counts[$code] = count(include base_path("resources/lang/{$code}/messages.php"));
        }

        return $counts;
    }
}

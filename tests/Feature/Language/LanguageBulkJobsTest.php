<?php

namespace Tests\Feature\Language;

use App\Http\Controllers\Admin\Settings\LanguageController;
use App\Jobs\SyncLanguagesWithMasterJob;
use App\Jobs\TranslateLanguageJob;
use App\Services\New\Language\LanguageService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
class LanguageBulkJobsTest extends TestCase
{
    private const LOCALE = 'fr';

    private string $localeDirectory;

    private string $probeViewPath;

    private array $languageFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (glob(base_path('resources/lang/*/*.php')) ?: [] as $path) {
            $this->languageFiles[$path] = (string) file_get_contents($path);
        }

        $this->localeDirectory = base_path('resources/lang/'.self::LOCALE);
        $this->probeViewPath = resource_path('views/language-bulk-probe-'.uniqid().'.blade.php');
        File::ensureDirectoryExists($this->localeDirectory);
        $this->writePending(keys: ['Alpha one', 'Beta two', 'Gamma three']);
        $this->forgetProgress();
    }

    protected function tearDown(): void
    {
        File::delete($this->probeViewPath);
        File::deleteDirectory($this->localeDirectory);

        foreach ($this->languageFiles as $path => $contents) {
            file_put_contents($path, $contents);
        }

        $this->forgetProgress();

        parent::tearDown();
    }

    public function test_translate_all_pushes_one_job_and_a_second_click_pushes_none(): void
    {
        Queue::fake();
        $controller = app(LanguageController::class);

        $first = $controller->getAutoTranslateAllMessages(lang: self::LOCALE)->getData(true);
        $second = $controller->getAutoTranslateAllMessages(lang: self::LOCALE)->getData(true);

        Queue::assertPushed(TranslateLanguageJob::class, 1);
        $this->assertTrue($first['started']);
        $this->assertFalse($second['started']);
        $this->assertSame(LanguageService::PROGRESS_RUNNING, $second['status']);
        $this->assertSame(3, $second['total']);
    }

    public function test_translate_all_pushes_nothing_when_no_key_is_pending(): void
    {
        Queue::fake();
        $this->writePending(keys: []);

        $response = app(LanguageController::class)->getAutoTranslateAllMessages(lang: self::LOCALE)->getData(true);

        Queue::assertNothingPushed();
        $this->assertFalse($response['started']);
    }

    public function test_a_run_translates_one_chunk_under_the_lock_and_dispatches_its_successor(): void
    {
        Queue::fake();
        Http::fake(fn (Request $request) => $this->providerEcho(request: $request));
        $this->writePending(keys: $this->keys(count: LanguageService::TRANSLATE_BATCH_SIZE + 5));
        $service = app(LanguageService::class);
        $service->startBulkTask(task: LanguageService::TASK_TRANSLATE, scope: self::LOCALE, total: LanguageService::TRANSLATE_BATCH_SIZE + 5);

        (new TranslateLanguageJob(locale: self::LOCALE))->handle($service);

        Queue::assertPushed(TranslateLanguageJob::class, 1);
        $progress = $service->getBulkProgress(task: LanguageService::TASK_TRANSLATE, scope: self::LOCALE);
        $this->assertSame(LanguageService::PROGRESS_RUNNING, $progress['status']);
        $this->assertSame(LanguageService::TRANSLATE_BATCH_SIZE, $progress['done']);
        $this->assertCount(LanguageService::TRANSLATE_BATCH_SIZE, include $this->localeDirectory.'/messages.php');
        $this->assertCount(5, include $this->localeDirectory.'/new-messages.php');
    }

    public function test_the_last_run_marks_the_task_done_and_dispatches_nothing(): void
    {
        Queue::fake();
        Http::fake(fn (Request $request) => $this->providerEcho(request: $request));
        $service = app(LanguageService::class);
        $service->startBulkTask(task: LanguageService::TASK_TRANSLATE, scope: self::LOCALE, total: 3);

        (new TranslateLanguageJob(locale: self::LOCALE))->handle($service);

        Queue::assertNothingPushed();
        $progress = $service->getBulkProgress(task: LanguageService::TASK_TRANSLATE, scope: self::LOCALE);
        $this->assertSame(LanguageService::PROGRESS_DONE, $progress['status']);
        $this->assertSame(3, $progress['done']);
        $this->assertSame([], include $this->localeDirectory.'/new-messages.php');
    }

    public function test_an_unavailable_provider_fails_the_task_without_a_successor(): void
    {
        Queue::fake();
        Http::fake(fn () => Http::response('', 500));
        $service = app(LanguageService::class);
        $service->startBulkTask(task: LanguageService::TASK_TRANSLATE, scope: self::LOCALE, total: 3);

        (new TranslateLanguageJob(locale: self::LOCALE))->handle($service);

        Queue::assertNothingPushed();
        $this->assertSame(
            LanguageService::PROGRESS_FAILED,
            $service->getBulkProgress(task: LanguageService::TASK_TRANSLATE, scope: self::LOCALE)['status'],
        );
    }

    public function test_the_progress_endpoint_returns_the_cached_counters(): void
    {
        $service = app(LanguageService::class);
        $service->startBulkTask(task: LanguageService::TASK_TRANSLATE, scope: self::LOCALE, total: 40);

        $response = app(LanguageController::class)->getBulkProgress(task: LanguageService::TASK_TRANSLATE, lang: self::LOCALE)->getData(true);

        $this->assertSame(LanguageService::PROGRESS_RUNNING, $response['status']);
        $this->assertSame(0, $response['done']);
        $this->assertSame(40, $response['total']);
        $this->assertStringContainsString(
            'language/bulk-progress/translate/'.self::LOCALE,
            route('admin.settings.system-setup.language.bulk-progress', ['task' => 'translate', 'lang' => self::LOCALE]),
        );
    }

    public function test_master_sync_pushes_one_job_and_a_second_click_pushes_none(): void
    {
        Queue::fake();
        $controller = app(LanguageController::class);

        $controller->syncSystemKeys();
        $controller->syncSystemKeys();

        Queue::assertPushed(SyncLanguagesWithMasterJob::class, 1);
    }

    public function test_master_sync_runs_in_bounded_chunks_with_a_successor(): void
    {
        Queue::fake();
        $service = app(LanguageService::class);
        $codes = $service->getSyncableLanguageCodes();
        $service->startBulkTask(task: LanguageService::TASK_SYNC, scope: LanguageService::TASK_SCOPE_ALL, total: count($codes));

        (new SyncLanguagesWithMasterJob(offset: 1))->handle($service);

        $progress = $service->getBulkProgress(task: LanguageService::TASK_SYNC, scope: LanguageService::TASK_SCOPE_ALL);
        $expectedNext = 1 + LanguageService::SYNC_LANGUAGES_PER_RUN;

        if ($expectedNext < count($codes)) {
            Queue::assertPushed(SyncLanguagesWithMasterJob::class, fn (SyncLanguagesWithMasterJob $job): bool => $job->offset === $expectedNext);
            $this->assertSame(LanguageService::PROGRESS_RUNNING, $progress['status']);
        } else {
            Queue::assertNothingPushed();
            $this->assertSame(LanguageService::PROGRESS_DONE, $progress['status']);
        }
    }

    public function test_the_last_master_sync_run_marks_the_task_done(): void
    {
        Queue::fake();
        $service = app(LanguageService::class);
        $codes = $service->getSyncableLanguageCodes();
        $service->startBulkTask(task: LanguageService::TASK_SYNC, scope: LanguageService::TASK_SCOPE_ALL, total: count($codes));

        (new SyncLanguagesWithMasterJob(offset: count($codes) - 1))->handle($service);

        Queue::assertNothingPushed();
        $this->assertSame(
            LanguageService::PROGRESS_DONE,
            $service->getBulkProgress(task: LanguageService::TASK_SYNC, scope: LanguageService::TASK_SCOPE_ALL)['status'],
        );
    }

    public function test_a_new_call_site_invalidates_the_cached_unused_key_scan(): void
    {
        $key = 'Bulk probe key '.uniqid();
        File::put($this->localeDirectory.'/messages.php', "<?php\n\nreturn [\n    '{$key}' => 'x',\n];\n");
        $service = app(LanguageService::class);

        $this->assertContains($key, $service->getUnusedTranslationKeys(language: self::LOCALE)['keys']);

        File::put($this->probeViewPath, "{{ translate('{$key}') }}\n");

        $this->assertNotContains($key, $service->getUnusedTranslationKeys(language: self::LOCALE)['keys']);
    }

    public function test_removing_unused_keys_skips_a_key_a_call_site_now_uses(): void
    {
        $usedKey = 'Bulk used key '.uniqid();
        $unusedKey = 'Bulk unused key '.uniqid();
        File::put($this->localeDirectory.'/messages.php', "<?php\n\nreturn [\n    '{$usedKey}' => 'x',\n    '{$unusedKey}' => 'y',\n];\n");
        $service = app(LanguageService::class);
        $service->getUnusedTranslationKeys(language: self::LOCALE);

        File::put($this->probeViewPath, "{{ translate('{$usedKey}') }}\n");
        $removed = $service->removeUnusedTranslationKeysAcrossLocales(keys: [$usedKey, $unusedKey]);

        $this->assertSame(1, $removed);
        $this->assertSame([$usedKey => 'x'], include $this->localeDirectory.'/messages.php');
    }

    public function test_a_run_past_its_budget_keeps_what_it_translated_and_leaves_the_rest_pending(): void
    {
        Http::fake(fn (Request $request) => $this->providerEcho(request: $request));
        $this->writePending(keys: $this->keys(count: 120));

        $result = app(LanguageService::class)->translateAllMessages(language: self::LOCALE, limit: 120, budgetSeconds: 0);

        $this->assertGreaterThan(0, $result['translated']);
        $this->assertLessThan(120, $result['translated']);
        $this->assertSame(120 - $result['translated'], $result['due']);
        $this->assertCount($result['translated'], include $this->localeDirectory.'/messages.php');
    }

    public function test_no_provider_call_follows_a_passed_deadline_while_splitting_a_miscounted_batch(): void
    {
        $requestCount = 0;
        Http::fake(function () use (&$requestCount) {
            $requestCount++;

            return Http::response([[['one line only', 'x']]]);
        });
        $this->writePending(keys: $this->keys(count: 40));

        $result = app(LanguageService::class)->translateAllMessages(language: self::LOCALE, limit: 40, budgetSeconds: 0);

        $this->assertSame(1, $requestCount);
        $this->assertSame(0, $result['translated']);
        $this->assertSame(40, $result['due']);
    }

    public function test_removing_unused_keys_keeps_a_key_the_base_master_list_still_holds(): void
    {
        $baseKey = 'Bulk base key '.uniqid();
        $baseFile = base_path('resources/lang/base/messages.php');
        File::put($this->localeDirectory.'/messages.php', "<?php\n\nreturn [\n    '{$baseKey}' => 'x',\n];\n");
        $baseMessages = include $baseFile;
        $baseMessages[$baseKey] = $baseKey;
        file_put_contents($baseFile, "<?php\n\nreturn ".var_export($baseMessages, true).";\n");
        refreshStaleLanguageFileOpcache(force: true);

        $removed = app(LanguageService::class)->removeUnusedTranslationKeysAcrossLocales(keys: [$baseKey]);

        $this->assertSame(0, $removed);
        $this->assertSame([$baseKey => 'x'], include $this->localeDirectory.'/messages.php');
        $this->assertArrayHasKey($baseKey, include $baseFile);
    }

    public function test_a_chunk_that_translates_nothing_fails_with_its_own_reason(): void
    {
        Queue::fake();
        Http::fake(fn (Request $request) => Http::response([[['', 'x']]]));
        $this->writePending(keys: ['Stall '.uniqid(), 'Stall '.uniqid(), 'Stall '.uniqid()]);
        $service = app(LanguageService::class);
        $service->startBulkTask(task: LanguageService::TASK_TRANSLATE, scope: self::LOCALE, total: 3);

        $status = $service->runTranslateChunk(language: self::LOCALE);

        $progress = $service->getBulkProgress(task: LanguageService::TASK_TRANSLATE, scope: self::LOCALE);
        $this->assertSame(LanguageService::PROGRESS_FAILED, $status);
        $this->assertSame(LanguageService::REASON_KEYS_UNTRANSLATABLE, $progress['reason']);
    }

    public function test_a_held_start_lock_refuses_a_second_start(): void
    {
        $service = app(LanguageService::class);
        $lock = Cache::lock('6v:language-task-start:'.LanguageService::TASK_TRANSLATE.':'.self::LOCALE, 10);
        $lock->get();

        $started = $service->startBulkTask(task: LanguageService::TASK_TRANSLATE, scope: self::LOCALE, total: 3);
        $lock->release();

        $this->assertFalse($started);
        $this->assertSame(
            LanguageService::PROGRESS_IDLE,
            $service->getBulkProgress(task: LanguageService::TASK_TRANSLATE, scope: self::LOCALE)['status'],
        );
        $this->assertTrue($service->startBulkTask(task: LanguageService::TASK_TRANSLATE, scope: self::LOCALE, total: 3));
    }

    private function providerEcho(Request $request): mixed
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $source = (string) $query['q'];
        $translated = implode("\n", array_map(fn (string $line): string => 'T '.$line, explode("\n", $source)));

        return Http::response([[[$translated, $source]]]);
    }

    private function writePending(array $keys): void
    {
        $entries = '';

        foreach ($keys as $key) {
            $entries .= "    '{$key}' => '{$key}',\n";
        }

        File::put($this->localeDirectory.'/messages.php', "<?php\n\nreturn [];\n");
        File::put($this->localeDirectory.'/new-messages.php', "<?php\n\nreturn [\n{$entries}];\n");
        refreshStaleLanguageFileOpcache(force: true);
    }

    private function keys(int $count): array
    {
        return array_map(fn (int $index): string => sprintf('Bulk key %04d', $index), range(1, $count));
    }

    private function forgetProgress(): void
    {
        Cache::forget('6v:language-task:'.LanguageService::TASK_TRANSLATE.':'.self::LOCALE);
        Cache::forget('6v:language-task:'.LanguageService::TASK_SYNC.':'.LanguageService::TASK_SCOPE_ALL);
    }
}

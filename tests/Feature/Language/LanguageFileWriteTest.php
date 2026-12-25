<?php

namespace Tests\Feature\Language;

use App\Services\New\Language\LanguageService;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class LanguageFileWriteTest extends TestCase
{
    private const LOCALE = 'zy';

    private const LOCK_HOLD_SECONDS = 1.5;

    private string $localeDirectory;

    private string $bufferDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->localeDirectory = base_path('resources/lang/'.self::LOCALE);
        $this->bufferDirectory = getTranslationBufferDirectory();

        File::ensureDirectoryExists($this->localeDirectory);
        File::ensureDirectoryExists($this->bufferDirectory);
        File::put($this->localeDirectory.'/messages.php', "<?php\n\nreturn [\n    'Kept' => 'Kept value',\n    'Removable' => 'Removable value',\n];\n");
        File::put($this->localeDirectory.'/new-messages.php', "<?php\n\nreturn [\n    'Pending' => 'Pending',\n];\n");
        File::delete(getStaleLanguageFileListPath());
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->localeDirectory);
        File::delete(getStaleLanguageFileListPath());

        parent::tearDown();
    }

    public function test_write_replaces_the_file_atomically_and_keeps_its_permissions(): void
    {
        $path = $this->localeDirectory.'/messages.php';
        chmod($path, 0640);

        $this->assertTrue(writeLanguageMessagesFile(path: $path, messages: ['Fresh' => 'Fresh value']));

        $this->assertSame(['Fresh' => 'Fresh value'], include $path);
        $this->assertSame(0640, fileperms($path) & 0777);
        $this->assertSame([], glob($this->localeDirectory.'/*.tmp'));
    }

    public function test_write_into_a_missing_directory_reports_failure(): void
    {
        $this->assertFalse(writeLanguageFileContents(path: $this->localeDirectory.'/absent/messages.php', contents: "<?php\n\nreturn [];\n"));
    }

    public function test_the_lock_is_reentrant_within_one_process(): void
    {
        $result = withLanguageFileLock(fn (): string => withLanguageFileLock(fn (): string => 'nested'));

        $this->assertSame('nested', $result);
    }

    public function test_a_written_file_is_recorded_for_opcache_refresh_once(): void
    {
        $path = $this->localeDirectory.'/messages.php';

        writeLanguageMessagesFile(path: $path, messages: ['One' => 'One']);
        writeLanguageMessagesFile(path: $path, messages: ['Two' => 'Two']);

        $this->assertSame([$path], file(getStaleLanguageFileListPath(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    }

    public function test_a_process_without_opcache_leaves_the_stale_list_for_the_web_workers(): void
    {
        writeLanguageMessagesFile(path: $this->localeDirectory.'/messages.php', messages: ['One' => 'One']);

        $this->assertFalse(isOpcacheActiveForThisProcess());
        $this->assertSame(0, refreshStaleLanguageFileOpcache(force: true));
        $this->assertFileExists(getStaleLanguageFileListPath());
    }

    public function test_language_service_writes_wait_for_the_lock(): void
    {
        $service = app(LanguageService::class);

        $elapsed = $this->measureWhileLockIsHeld(fn () => $service->deleteTranslationKey(language: self::LOCALE, key: 'Removable'));

        $this->assertGreaterThanOrEqual(self::LOCK_HOLD_SECONDS - 0.5, $elapsed);
        $this->assertSame(['Kept' => 'Kept value'], include $this->localeDirectory.'/messages.php');
    }

    public function test_lang_commands_wait_for_the_lock(): void
    {
        $elapsed = $this->measureWhileLockIsHeld(fn () => $this->artisan('lang:consolidate', ['--fix' => true, '--locale' => self::LOCALE])->assertSuccessful());

        $this->assertGreaterThanOrEqual(self::LOCK_HOLD_SECONDS - 0.5, $elapsed);
        $this->assertArrayHasKey('Pending', include $this->localeDirectory.'/messages.php');
        $this->assertSame([], include $this->localeDirectory.'/new-messages.php');
    }

    public function test_a_stale_list_entry_makes_an_opcache_process_recompile_the_language_file(): void
    {
        $workDirectory = storage_path('framework/testing-opcache-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($workDirectory);
        $scriptPath = $workDirectory.'/probe.php';
        File::put($scriptPath, $this->opcacheProbeScript(workDirectory: $workDirectory));

        $command = sprintf(
            '%s -d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.validate_timestamps=0 -d opcache.file_update_protection=0 %s 2>&1',
            escapeshellarg(PHP_BINARY),
            escapeshellarg($scriptPath),
        );
        exec($command, $output, $status);
        File::deleteDirectory($workDirectory);

        if (($output[0] ?? '') === 'opcache-unavailable') {
            $this->markTestSkipped('OPcache cannot be enabled for the CLI here.');
        }

        $this->assertSame(0, $status, implode("\n", $output));
        $this->assertSame(['first', 'first', 'claimed:1', 'second', 'list-gone'], $output);
    }

    private function measureWhileLockIsHeld(callable $operation): float
    {
        $script = sprintf(
            '$h = fopen(%s, "c"); flock($h, LOCK_EX); echo "locked\n"; usleep(%d); flock($h, LOCK_UN);',
            var_export($this->bufferDirectory.'/.lock', true),
            (int) (self::LOCK_HOLD_SECONDS * 1_000_000),
        );
        $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w']], $pipes);
        $this->assertSame("locked\n", fgets($pipes[1]));

        $startedAt = microtime(true);
        $operation();
        $elapsed = microtime(true) - $startedAt;

        fclose($pipes[1]);
        proc_close($process);

        return $elapsed;
    }

    private function opcacheProbeScript(string $workDirectory): string
    {
        return '<?php'."\n"
            .'function storage_path($path = "") { return '.var_export($workDirectory, true).'.($path === "" ? "" : "/".$path); }'."\n"
            .'function base_path($path = "") { return '.var_export(base_path(), true).'.($path === "" ? "" : "/".$path); }'."\n"
            .'require '.var_export(base_path('app/Utils/language.php'), true).';'."\n"
            .'if (! isOpcacheActiveForThisProcess()) { echo "opcache-unavailable\n"; exit(0); }'."\n"
            .'mkdir(getTranslationBufferDirectory(), 0775, true);'."\n"
            .'$file = '.var_export($workDirectory.'/messages.php', true).';'."\n"
            .'file_put_contents($file, "<?php return [\'state\' => \'first\'];");'."\n"
            .'touch($file, time() - 60);'."\n"
            .'echo (include $file)["state"], "\n";'."\n"
            .'file_put_contents($file, "<?php return [\'state\' => \'second\'];");'."\n"
            .'touch($file, time() - 30);'."\n"
            .'echo (include $file)["state"], "\n";'."\n"
            .'file_put_contents(getStaleLanguageFileListPath(), $file."\n");'."\n"
            .'echo "claimed:", refreshStaleLanguageFileOpcache(force: true), "\n";'."\n"
            .'echo (include $file)["state"], "\n";'."\n"
            .'echo is_file(getStaleLanguageFileListPath()) ? "list-kept" : "list-gone", "\n";'."\n";
    }
}

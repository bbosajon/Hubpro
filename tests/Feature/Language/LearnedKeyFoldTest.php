<?php

namespace Tests\Feature\Language;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class LearnedKeyFoldTest extends TestCase
{
    private const LOCALE = 'zz';

    private string $localeDirectory;

    private string $bufferDirectory;

    private string $originalBase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->localeDirectory = base_path('resources/lang/'.self::LOCALE);
        $this->bufferDirectory = getTranslationBufferDirectory();
        $this->originalBase = (string) file_get_contents(getBaseLanguageMessagesPath());

        File::ensureDirectoryExists($this->localeDirectory);
        File::put($this->localeDirectory.'/messages.php', "<?php\n\nreturn [];\n");
        File::put($this->localeDirectory.'/new-messages.php', "<?php\n\nreturn [\n    'Existing' => 'Existing',\n];\n");
        File::delete(File::glob($this->bufferDirectory.'/*'));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->localeDirectory);
        File::delete(File::glob($this->bufferDirectory.'/'.self::LOCALE.'.*'));
        file_put_contents(getBaseLanguageMessagesPath(), $this->originalBase);

        parent::tearDown();
    }

    public function test_unknown_keys_are_buffered_and_new_messages_file_is_untouched(): void
    {
        $path = $this->localeDirectory.'/new-messages.php';
        $before = file_get_contents($path);
        $keys = $this->uniqueKeys(count: 20);

        foreach ($keys as $key) {
            getOrPutTranslateMessageValueByKey(local: self::LOCALE, key: $key);
            getOrPutTranslateMessageValueByKey(local: self::LOCALE, key: $key);
        }

        $this->assertSame($before, file_get_contents($path));
        $lines = file($this->bufferDirectory.'/'.self::LOCALE.'.log', FILE_IGNORE_NEW_LINES);
        $this->assertCount(20, $lines);
        $this->assertSame(self::LOCALE."\t".$keys[0], $lines[0]);
    }

    public function test_the_key_still_renders_as_itself(): void
    {
        $key = 'Render sentence '.uniqid();

        $this->assertSame($key, getOrPutTranslateMessageValueByKey(local: self::LOCALE, key: $key));
    }

    public function test_unpersistable_keys_are_not_buffered(): void
    {
        getOrPutTranslateMessageValueByKey(local: self::LOCALE, key: '12345');

        $this->assertFileDoesNotExist($this->bufferDirectory.'/'.self::LOCALE.'.log');
    }

    public function test_fold_adds_exactly_the_buffered_keys(): void
    {
        $keys = $this->bufferKeys(count: 5);

        $this->artisan('lang:fold-learned', ['--locale' => self::LOCALE])->assertSuccessful();

        $new = include $this->localeDirectory.'/new-messages.php';
        $this->assertSame(array_merge(['Existing'], $keys), array_keys($new));
        $this->assertFileDoesNotExist($this->bufferDirectory.'/'.self::LOCALE.'.log');
        $this->assertFileDoesNotExist($this->bufferDirectory.'/'.self::LOCALE.'.processing');
        $this->assertSame(0, $this->lint($this->localeDirectory.'/new-messages.php'));
    }

    public function test_two_buffers_folded_in_sequence_lose_nothing(): void
    {
        $first = $this->bufferKeys(count: 3);
        $this->artisan('lang:fold-learned', ['--locale' => self::LOCALE])->assertSuccessful();
        $second = $this->bufferKeys(count: 3);
        $this->artisan('lang:fold-learned', ['--locale' => self::LOCALE])->assertSuccessful();

        $new = include $this->localeDirectory.'/new-messages.php';
        $this->assertSame(array_merge(['Existing'], $first, $second), array_keys($new));
    }

    public function test_a_leftover_processing_file_is_folded_before_the_log(): void
    {
        $leftover = $this->uniqueKeys(count: 2);
        File::put($this->bufferDirectory.'/'.self::LOCALE.'.processing', self::LOCALE."\t".$leftover[0]."\n".self::LOCALE."\t".$leftover[1]."\n");
        $fresh = $this->bufferKeys(count: 2);

        $this->artisan('lang:fold-learned', ['--locale' => self::LOCALE])->assertSuccessful();

        $new = include $this->localeDirectory.'/new-messages.php';
        $this->assertSame(array_merge(['Existing'], $leftover, $fresh), array_keys($new));
    }

    public function test_the_guard_is_reapplied_and_keys_in_messages_are_skipped(): void
    {
        File::put($this->localeDirectory.'/messages.php', "<?php\n\nreturn [\n    'Already translated' => 'Done',\n];\n");
        File::ensureDirectoryExists($this->bufferDirectory);
        File::put($this->bufferDirectory.'/'.self::LOCALE.'.log', self::LOCALE."\t12345\n".self::LOCALE."\tAlready translated\n");

        $this->artisan('lang:fold-learned', ['--locale' => self::LOCALE])->assertSuccessful();

        $this->assertSame(['Existing'], array_keys(include $this->localeDirectory.'/new-messages.php'));
    }

    public function test_a_locale_without_messages_file_adds_to_base_only(): void
    {
        File::delete($this->localeDirectory.'/messages.php');
        $baseBefore = file_get_contents(getBaseLanguageMessagesPath());
        $key = $this->uniqueKeys(count: 1)[0];

        getOrPutTranslateMessageValueByKey(local: self::LOCALE, key: $key);
        $this->assertSame($baseBefore, file_get_contents(getBaseLanguageMessagesPath()));

        $this->artisan('lang:fold-learned', ['--locale' => self::LOCALE])->assertSuccessful();

        $this->assertArrayHasKey($key, include getBaseLanguageMessagesPath());
        $this->assertSame(['Existing'], array_keys(include $this->localeDirectory.'/new-messages.php'));
    }

    public function test_a_parse_error_in_a_language_file_never_reaches_the_caller(): void
    {
        $path = $this->localeDirectory.'/broken.php';
        File::put($path, "<?php\n\nreturn [ 'a' => ;\n");

        $this->assertSame([], loadLanguageMessagesFile(path: $path));
        $this->assertNull(readLanguageMessagesFile(path: $path));
        $this->assertSame([], readLanguageMessagesFile(path: $this->localeDirectory.'/missing.php'));
    }

    public function test_fold_aborts_a_locale_whose_file_exists_but_cannot_be_read(): void
    {
        $path = $this->localeDirectory.'/new-messages.php';
        $partial = "<?php\n\nreturn [\n    'Existing' => 'Exi";
        File::put($path, $partial);
        $keys = $this->bufferKeys(count: 2);

        $this->artisan('lang:fold-learned', ['--locale' => self::LOCALE])->assertFailed();

        $this->assertSame($partial, file_get_contents($path));
        $processingPath = $this->bufferDirectory.'/'.self::LOCALE.'.processing';
        $this->assertFileExists($processingPath);
        $this->assertStringContainsString($keys[0], (string) file_get_contents($processingPath));
    }

    public function test_an_aborted_fold_keeps_both_buffers_and_folds_them_once_the_file_is_readable(): void
    {
        $path = $this->localeDirectory.'/new-messages.php';
        File::put($path, "<?php\n\nreturn 'not an array';\n");
        $first = $this->bufferKeys(count: 2);
        $this->artisan('lang:fold-learned', ['--locale' => self::LOCALE])->assertFailed();
        $second = $this->bufferKeys(count: 2);
        $this->artisan('lang:fold-learned', ['--locale' => self::LOCALE])->assertFailed();

        $this->assertFileExists($this->bufferDirectory.'/'.self::LOCALE.'.log');

        File::put($path, "<?php\n\nreturn [\n    'Existing' => 'Existing',\n];\n");
        $this->artisan('lang:fold-learned', ['--locale' => self::LOCALE])->assertSuccessful();

        $this->assertSame(array_merge(['Existing'], $first, $second), array_keys(include $path));
    }

    public function test_language_file_lock_runs_the_callback_and_returns_its_value(): void
    {
        $this->assertSame('done', withLanguageFileLock(fn (): string => 'done'));
    }

    private function bufferKeys(int $count): array
    {
        $keys = $this->uniqueKeys(count: $count);
        File::ensureDirectoryExists($this->bufferDirectory);
        File::append($this->bufferDirectory.'/'.self::LOCALE.'.log', implode('', array_map(fn (string $key): string => self::LOCALE."\t".$key."\n", $keys)));

        return $keys;
    }

    private function uniqueKeys(int $count): array
    {
        $token = ucfirst(bin2hex(random_bytes(4)));

        return array_map(fn (int $index): string => 'Learned sentence '.$token.' number '.str_repeat('x', $index + 1), range(0, $count - 1));
    }

    private function lint(string $path): int
    {
        exec('php -l '.escapeshellarg($path).' 2>&1', $output, $status);

        return $status;
    }
}

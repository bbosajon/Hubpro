<?php

namespace Tests\Feature\Translation;

use App\Services\New\Language\LanguageService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DefaultLanguageTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const TEMPORARY_LANGUAGE = 'zztest';

    private const ARABIC = 'sa';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(base_path('resources/lang/'.self::TEMPORARY_LANGUAGE));
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_language_missing_a_key_shows_the_base_text(): void
    {
        $baseMessages = include getBaseLanguageMessagesPath();
        File::ensureDirectoryExists(base_path('resources/lang/'.self::TEMPORARY_LANGUAGE));
        File::put(base_path('resources/lang/'.self::TEMPORARY_LANGUAGE.'/messages.php'), "<?php\n\nreturn [];\n");

        $key = $this->baseKeyWithItsOwnText(baseMessages: $baseMessages);

        $this->assertSame($baseMessages[$key], getOrPutTranslateMessageValueByKey(local: self::TEMPORARY_LANGUAGE, key: $key));
    }

    public function test_a_new_key_is_added_to_the_base_file(): void
    {
        $key = 'Freshly learned base sentence '.uniqid();

        $baseBefore = file_get_contents(getBaseLanguageMessagesPath());

        $this->assertSame($key, getOrPutTranslateMessageValueByKey(local: 'en', key: $key));

        $this->assertSame($baseBefore, file_get_contents(getBaseLanguageMessagesPath()));
        $this->assertStringContainsString("en\t".$key."\n", (string) file_get_contents(getTranslationBufferDirectory().'/en.log'));

        $this->artisan('lang:fold-learned', ['--locale' => 'en'])->assertSuccessful();

        $this->assertArrayHasKey($key, include getBaseLanguageMessagesPath());
    }

    public function test_a_new_language_is_copied_from_the_base_file(): void
    {
        $baseMessages = include getBaseLanguageMessagesPath();
        $key = $this->baseKeyWithItsOwnText(baseMessages: $baseMessages);

        app(LanguageService::class)->create(
            data: ['name' => 'Temporary', 'code' => self::TEMPORARY_LANGUAGE],
            languages: [['id' => 1, 'name' => 'english', 'code' => 'en', 'status' => 1, 'default' => true]],
        );

        $pending = include base_path('resources/lang/'.self::TEMPORARY_LANGUAGE.'/new-messages.php');

        $this->assertSame($baseMessages[$key], $pending[$key]);
    }

    public function test_only_the_default_language_cannot_be_deleted(): void
    {
        $languageService = app(LanguageService::class);
        $arabicDefault = $this->languages(defaultCode: self::ARABIC);
        $englishDefault = $this->languages(defaultCode: 'en');

        $this->assertNull($languageService->getDeleteBlockReason(code: 'en', languages: $arabicDefault));
        $this->assertSame(LanguageService::REASON_DEFAULT_LANGUAGE, $languageService->getDeleteBlockReason(code: self::ARABIC, languages: $arabicDefault));
        $this->assertSame(LanguageService::REASON_DEFAULT_LANGUAGE, $languageService->getDeleteBlockReason(code: 'en', languages: $englishDefault));
        $this->assertNull($languageService->getDeleteBlockReason(code: 'bd', languages: $arabicDefault));
    }

    public function test_deleting_a_language_keeps_its_framework_files(): void
    {
        $directory = base_path('resources/lang/'.self::TEMPORARY_LANGUAGE);
        app(LanguageService::class)->create(
            data: ['name' => 'Temporary', 'code' => self::TEMPORARY_LANGUAGE],
            languages: $this->languages(defaultCode: self::ARABIC),
        );
        File::put($directory.'/validation.php', "<?php\n\nreturn [];\n");

        app(LanguageService::class)->delete(id: self::TEMPORARY_LANGUAGE, languages: $this->languages(defaultCode: self::ARABIC));

        $this->assertFileDoesNotExist($directory.'/messages.php');
        $this->assertFileDoesNotExist($directory.'/new-messages.php');
        $this->assertFileExists($directory.'/validation.php');
    }

    public function test_deleting_a_language_without_framework_files_removes_its_folder(): void
    {
        app(LanguageService::class)->create(
            data: ['name' => 'Temporary', 'code' => self::TEMPORARY_LANGUAGE],
            languages: $this->languages(defaultCode: self::ARABIC),
        );

        app(LanguageService::class)->delete(id: self::TEMPORARY_LANGUAGE, languages: $this->languages(defaultCode: self::ARABIC));

        $this->assertDirectoryDoesNotExist(base_path('resources/lang/'.self::TEMPORARY_LANGUAGE));
    }

    public function test_rendering_a_page_adds_its_new_key_to_the_base_file(): void
    {
        $key = 'Freshly rendered page sentence '.uniqid();

        Blade::render("{{ translate('{$key}') }}");
        $this->assertArrayNotHasKey($key, include getBaseLanguageMessagesPath());

        $this->artisan('lang:fold-learned')->assertSuccessful();

        $this->assertArrayHasKey($key, include getBaseLanguageMessagesPath());
    }

    public function test_the_default_language_comes_first_in_the_content_languages(): void
    {
        $languageService = app(LanguageService::class);
        $languages = $this->languages(defaultCode: self::ARABIC);

        $this->assertSame([self::ARABIC, 'en', 'bd'], $languageService->orderSupportedCodes(codes: ['en', 'bd', self::ARABIC], languages: $languages));
        $this->assertSame([self::ARABIC, 'en'], $languageService->orderSupportedCodes(codes: ['en', 'bd', self::ARABIC], languages: $languages, excludedCode: 'bd'));
    }

    public function test_the_prefill_reads_rows_first_and_the_base_value_only_for_the_default(): void
    {
        $translations = [['locale' => 'bd', 'key' => 'name', 'value' => 'বাংলা']];
        $defaultLanguage = getSystemDefaultLanguage();
        $otherLanguage = $defaultLanguage === 'en' ? 'fr' : 'en';

        $this->assertSame('বাংলা', getLocaleFieldValue(translations: $translations, locale: 'bd', field: 'name', baseValue: 'Main value'));
        $this->assertSame('Main value', getLocaleFieldValue(translations: $translations, locale: $defaultLanguage, field: 'name', baseValue: 'Main value'));
        $this->assertSame('', getLocaleFieldValue(translations: $translations, locale: $otherLanguage, field: 'name', baseValue: 'Main value'));
    }

    public function test_inactive_languages_are_left_out_of_the_form_tabs(): void
    {
        $allowedCodes = [getSystemDefaultLanguage(), ...getActiveLanguageCodes()];

        $this->assertSame(getSystemDefaultLanguage(), getContentLanguages()[0]);
        $this->assertSame([], array_values(array_diff(getContentLanguages(), $allowedCodes)));
    }

    private function languages(string $defaultCode): array
    {
        return [
            ['id' => 1, 'name' => 'english', 'code' => 'en', 'direction' => 'ltr', 'status' => 1, 'default' => $defaultCode === 'en'],
            ['id' => 2, 'name' => 'Arabic', 'code' => self::ARABIC, 'direction' => 'rtl', 'status' => 1, 'default' => $defaultCode === self::ARABIC],
            ['id' => 3, 'name' => 'Bangla', 'code' => 'bd', 'direction' => 'ltr', 'status' => 1, 'default' => $defaultCode === 'bd'],
        ];
    }

    private function baseKeyWithItsOwnText(array $baseMessages): string
    {
        foreach ($baseMessages as $key => $text) {
            if (is_string($text) && $text !== (string) $key && normalizeTranslationKey(key: (string) $key) === (string) $key) {
                return (string) $key;
            }
        }

        $this->markTestSkipped('The base language file has no key whose text differs from the key.');
    }
}

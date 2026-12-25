<?php

namespace Tests\Feature\Translation;

use App\Enums\LanguageList;
use App\Services\New\Language\LanguageCodeConversionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class LanguageCodeConversionTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private LanguageCodeConversionService $conversionService;

    private string $sandbox;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->sandbox = storage_path('framework/testing/language-conversion-'.uniqid());
        File::ensureDirectoryExists($this->sandbox.'/lang/sa');
        File::put($this->sandbox.'/lang/sa/messages.php', "<?php\n\nreturn ['Hello' => 'مرحبا'];\n");
        $this->conversionService = new class($this->sandbox) extends LanguageCodeConversionService
        {
            public function __construct(private readonly string $sandbox) {}

            protected function languageDirectoryPath(string $code): string
            {
                return $this->sandbox.'/lang/'.$code;
            }
        };
        $this->storeLanguages(languages: [
            ['id' => 1, 'name' => 'english', 'code' => 'en', 'direction' => 'ltr', 'status' => 1, 'default' => true],
            ['id' => 2, 'name' => 'Arabic', 'code' => 'sa', 'direction' => 'rtl', 'status' => 1, 'default' => false],
            ['id' => 3, 'name' => 'Arabic', 'code' => 'ae', 'direction' => 'rtl', 'status' => 1, 'default' => false],
            ['id' => 4, 'name' => 'Urdu', 'code' => 'pk', 'direction' => 'rtl', 'status' => 1, 'default' => false],
            ['id' => 5, 'name' => 'Chinese', 'code' => 'cn', 'direction' => 'ltr', 'status' => 1, 'default' => false],
            ['id' => 6, 'name' => 'Turkish', 'code' => 'tr', 'direction' => 'ltr', 'status' => 1, 'default' => false],
            ['id' => 7, 'name' => 'বাংলা', 'code' => 'bd', 'direction' => 'ltr', 'status' => 1, 'default' => false],
            ['id' => 8, 'name' => 'My language', 'code' => 'xx', 'direction' => 'ltr', 'status' => 1, 'default' => false],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->sandbox);
        $this->restoreLanguageFiles();
        Cache::flush();

        parent::tearDown();
    }

    public function test_each_install_builds_its_own_map_from_names_then_countries(): void
    {
        $map = collect($this->conversionService->buildLegacyCodeMap())->keyBy('from');

        $this->assertSame(['ar', LanguageCodeConversionService::REASON_NAME], [$map['sa']['to'], $map['sa']['reason']]);
        $this->assertSame(['ur', LanguageCodeConversionService::REASON_NAME], [$map['pk']['to'], $map['pk']['reason']]);
        $this->assertSame('zh-CN', $map['cn']['to']);
        $this->assertSame('bn', $map['bd']['to']);
        $this->assertNull($map['ae']['to']);
        $this->assertSame(LanguageCodeConversionService::REASON_TAKEN, $map['ae']['reason']);
        $this->assertNull($map['xx']['to']);
        $this->assertSame(LanguageCodeConversionService::REASON_UNRESOLVED, $map['xx']['reason']);
        $this->assertFalse($map->has('tr'));
        $this->assertFalse($map->has('en'));
    }

    public function test_conversion_renames_codes_rows_and_aliases_and_is_safe_to_run_again(): void
    {
        DB::table('translations')->insert(['translationable_type' => 'Probe', 'translationable_id' => 999001, 'locale' => 'sa', 'key' => 'name', 'value' => 'اسم']);

        $result = $this->conversionService->convertAll();

        $codes = array_column($this->readSetting(type: 'language'), 'code');
        $this->assertEqualsCanonicalizing(['en', 'ar', 'ae', 'ur', 'zh-CN', 'tr', 'bn', 'xx'], $codes);
        $this->assertSame('ar', DB::table('translations')->where('translationable_id', 999001)->value('locale'));
        $this->assertFileExists($this->sandbox.'/lang/ar/messages.php');
        $this->assertDirectoryDoesNotExist($this->sandbox.'/lang/sa');
        $this->assertSame(['sa' => 'ar', 'pk' => 'ur', 'cn' => 'zh-CN', 'bd' => 'bn'], array_intersect_key($this->conversionService->getAliases(), array_flip(['sa', 'pk', 'cn', 'bd'])));
        $this->assertEqualsCanonicalizing(['ae', 'xx'], array_column($result['needs_review'], 'from'));
        $this->assertSame('rtl', collect($this->readSetting(type: 'language'))->firstWhere('code', 'ur')['direction']);

        $second = $this->conversionService->convertAll();

        $this->assertSame([], $second['converted']);
        $this->assertEqualsCanonicalizing(['ae', 'xx'], array_column($second['needs_review'], 'from'));
    }

    public function test_an_admin_can_choose_the_language_for_an_unresolved_code(): void
    {
        $this->conversionService->convertAll();

        $this->assertNull($this->conversionService->convertCode(from: 'xx', to: 'sw'));
        $this->assertSame(LanguageCodeConversionService::REASON_TAKEN, $this->conversionService->convertCode(from: 'ae', to: 'ar'));
        $this->assertContains('sw', array_column($this->readSetting(type: 'language'), 'code'));
        $this->assertNotContains('xx', array_column($this->conversionService->getConversionReport()['needs_review'], 'from'));
    }

    public function test_the_standard_list_knows_direction_and_aliases(): void
    {
        $this->assertTrue(LanguageList::isRtl(code: 'ur'));
        $this->assertFalse(LanguageList::isRtl(code: 'bn'));
        $this->assertSame('he', LanguageList::canonical(code: 'iw'));
        $this->assertSame('bn', LanguageList::findByName(name: 'Bangla'));
    }

    private function storeLanguages(array $languages): void
    {
        DB::table('business_settings')->updateOrInsert(['type' => 'language'], ['value' => json_encode($languages)]);
        DB::table('business_settings')->updateOrInsert(['type' => 'pnc_language'], ['value' => json_encode(array_column($languages, 'code'))]);
        DB::table('business_settings')->whereIn('type', ['language_code_aliases', 'language_code_conversion'])->delete();
    }

    private function readSetting(string $type): array
    {
        return json_decode((string) DB::table('business_settings')->where('type', $type)->value('value'), true) ?: [];
    }
}

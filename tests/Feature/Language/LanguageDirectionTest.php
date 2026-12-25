<?php

namespace Tests\Feature\Language;

use App\Http\Requests\Admin\Setting\System\LanguageAddRequest;
use App\Http\Requests\Admin\Setting\System\LanguageUpdateRequest;
use App\Services\New\Language\LanguageService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class LanguageDirectionTest extends TestCase
{
    private const RTL_LISTED_CODE = 'ur';

    private const LTR_LISTED_CODE = 'fr';

    private array $createdDirectories = [];

    protected function tearDown(): void
    {
        foreach ($this->createdDirectories as $directory) {
            File::deleteDirectory($directory);
        }

        parent::tearDown();
    }

    public function test_added_language_keeps_the_direction_the_admin_picked(): void
    {
        $added = $this->createLanguage(code: self::LTR_LISTED_CODE, direction: LanguageService::DIRECTION_RTL);

        $this->assertSame(LanguageService::DIRECTION_RTL, $this->findRow(languages: $added, code: self::LTR_LISTED_CODE)['direction']);
    }

    public function test_added_language_falls_back_to_the_locale_direction_without_a_choice(): void
    {
        $added = $this->createLanguage(code: self::RTL_LISTED_CODE, direction: null);

        $this->assertSame(LanguageService::DIRECTION_RTL, $this->findRow(languages: $added, code: self::RTL_LISTED_CODE)['direction']);
    }

    public function test_updated_language_saves_the_submitted_direction(): void
    {
        $languages = app(LanguageService::class)->update(
            id: 'ar',
            data: ['name' => 'Arabic', 'direction' => LanguageService::DIRECTION_LTR],
            languages: $this->storedLanguages(),
        );

        $this->assertSame(LanguageService::DIRECTION_LTR, $this->findRow(languages: $languages, code: 'ar')['direction']);
        $this->assertSame(LanguageService::DIRECTION_LTR, $this->findRow(languages: $languages, code: 'en')['direction']);
    }

    public function test_updated_language_keeps_its_direction_without_a_choice(): void
    {
        $languages = app(LanguageService::class)->update(
            id: 'ar',
            data: ['name' => 'Arabic'],
            languages: $this->storedLanguages(),
        );

        $this->assertSame(LanguageService::DIRECTION_RTL, $this->findRow(languages: $languages, code: 'ar')['direction']);
    }

    public function test_requests_reject_an_unknown_direction(): void
    {
        foreach ([LanguageAddRequest::class, LanguageUpdateRequest::class] as $requestClass) {
            $rules = (new $requestClass(languageService: app(LanguageService::class)))->rules();

            $this->assertTrue(Validator::make(['direction' => 'up'], ['direction' => $rules['direction']])->fails(), $requestClass);
            $this->assertFalse(Validator::make(['direction' => LanguageService::DIRECTION_RTL], ['direction' => $rules['direction']])->fails(), $requestClass);
        }
    }

    private function createLanguage(string $code, ?string $direction): array
    {
        $directory = base_path('resources/lang/'.$code);
        $this->assertDirectoryDoesNotExist($directory);
        $this->createdDirectories[] = $directory;

        return app(LanguageService::class)->create(
            data: ['code' => $code, 'name' => null, 'direction' => $direction],
            languages: $this->storedLanguages(),
        )['languages'];
    }

    private function storedLanguages(): array
    {
        return [
            ['id' => 1, 'name' => 'english', 'code' => 'en', 'direction' => LanguageService::DIRECTION_LTR, 'status' => 1, 'default' => true],
            ['id' => 2, 'name' => 'Arabic', 'code' => 'ar', 'direction' => LanguageService::DIRECTION_RTL, 'status' => 1, 'default' => false],
        ];
    }

    private function findRow(array $languages, string $code): array
    {
        return collect($languages)->firstWhere('code', $code);
    }
}

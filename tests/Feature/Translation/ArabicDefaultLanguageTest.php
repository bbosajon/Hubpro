<?php

namespace Tests\Feature\Translation;

use App\Http\Requests\Admin\Category\AddRequest;
use App\Models\BusinessSetting;
use App\Models\NotificationMessage;
use App\Models\Translation;
use App\Services\New\BusinessSettingService;
use App\Services\New\CategoryService;
use App\Services\New\NotificationMessageService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as ValidationValidator;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ArabicDefaultLanguageTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ARABIC = 'sa';

    private const LANGUAGE_SETTINGS = ['language', 'pnc_language'];

    private array $originalSettings = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->useArabicAsDefault();
    }

    protected function tearDown(): void
    {
        $this->restoreSettings();
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_the_default_language_fills_the_base_column_and_every_language_gets_a_row(): void
    {
        $this->assertSame(self::ARABIC, getSystemDefaultLanguage());
        $this->assertSame([self::ARABIC, 'en'], getContentLanguages());

        $messageService = app(NotificationMessageService::class);
        $message = $this->requireFixture(NotificationMessage::query()->orderBy('id')->first(), 'notification message');
        $arabicText = 'رسالة '.uniqid();

        $updated = $messageService->update(id: $message->id, data: [
            'lang' => [self::ARABIC, 'en'],
            'message' => [$arabicText, 'English message'],
        ]);

        $rows = Translation::query()
            ->where('translationable_type', $updated::class)
            ->where('translationable_id', $updated->id)
            ->where('key', $updated->key)
            ->pluck('value', 'locale');

        $this->assertSame($arabicText, $updated->getRawOriginal('message'));
        $this->assertSame('English message', $rows['en']);
        $this->assertSame($arabicText, $rows[self::ARABIC]);
        $this->assertSame(
            [self::ARABIC => $arabicText, 'en' => 'English message'],
            $messageService->localeValues(record: $updated, field: $updated->key, languages: [self::ARABIC, 'en'], baseValue: $updated->getRawOriginal('message')),
        );
    }

    public function test_english_is_optional_when_another_language_is_the_default(): void
    {
        $this->assertFalse($this->categoryNameValidator(names: ['فئة', ''])->fails());
        $this->assertTrue($this->categoryNameValidator(names: ['', 'Category'])->fails());
    }

    private function categoryNameValidator(array $names): ValidationValidator
    {
        $request = new AddRequest(categoryService: app(CategoryService::class));
        $request->initialize(query: ['lang' => [self::ARABIC, 'en'], 'name' => $names]);
        $nameRules = array_filter($request->rules(), fn (string $field) => str_starts_with($field, 'name'), ARRAY_FILTER_USE_KEY);

        return Validator::make($request->all(), $nameRules, $request->messages());
    }

    private function useArabicAsDefault(): void
    {
        getWebConfig(name: 'default_language_test_loader_'.uniqid());
        $settings = RequestMemo::remember(key: 'web-config:table', resolver: fn () => app(BusinessSettingService::class)->getCachedList());

        $values = [
            'language' => json_encode([
                ['id' => 1, 'name' => 'english', 'code' => 'en', 'direction' => 'ltr', 'status' => 1, 'default' => false],
                ['id' => 2, 'name' => 'Arabic', 'code' => self::ARABIC, 'direction' => 'rtl', 'status' => 1, 'default' => true],
            ]),
            'pnc_language' => json_encode(['en', self::ARABIC]),
        ];

        foreach ($values as $type => $value) {
            $setting = $settings->firstWhere('type', $type);

            if ($setting === null) {
                $settings->push(new BusinessSetting(['type' => $type, 'value' => $value]));

                continue;
            }

            $this->originalSettings[$type] = $setting->getAttribute('value');
            $setting->setAttribute('value', $value);
        }

        Cache::flush();
    }

    private function restoreSettings(): void
    {
        $settings = RequestMemo::remember(key: 'web-config:table', resolver: fn () => app(BusinessSettingService::class)->getCachedList());

        foreach ($this->originalSettings as $type => $value) {
            $settings?->firstWhere('type', $type)?->setAttribute('value', $value);
        }

        Cache::flush();
    }
}

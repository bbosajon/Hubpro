<?php

namespace Tests\Feature\Translation;

use App\Services\New\Language\LanguageDefaultRebaseService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DefaultLanguageRebaseTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const BRAND = 'App\Models\Brand';

    private const MESSAGE = 'App\Models\NotificationMessage';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_switching_default_uses_the_new_language_text_when_it_exists(): void
    {
        $brandId = $this->brand(name: 'علامة', rows: ['ar' => 'علامة', 'bn' => 'ব্র্যান্ড', 'en' => 'Brand']);

        $summary = app(LanguageDefaultRebaseService::class)->rebase(from: 'ar', to: 'bn');

        $this->assertSame('ব্র্যান্ড', DB::table('brands')->where('id', $brandId)->value('name'));
        $this->assertSame('علامة', $this->row(type: self::BRAND, id: $brandId, locale: 'ar', key: 'name'));
        $this->assertGreaterThanOrEqual(1, $summary[self::BRAND]['updated']);
    }

    public function test_switching_default_copies_the_main_value_when_the_new_language_has_no_text(): void
    {
        $brandId = $this->brand(name: 'علامة', rows: ['ar' => 'علامة']);

        app(LanguageDefaultRebaseService::class)->rebase(from: 'ar', to: 'bn');

        $this->assertSame('علامة', DB::table('brands')->where('id', $brandId)->value('name'));
        $this->assertSame('علامة', $this->row(type: self::BRAND, id: $brandId, locale: 'bn', key: 'name'));
    }

    public function test_an_old_record_keeps_its_previous_default_text_as_a_row(): void
    {
        $brandId = $this->brand(name: 'Old English brand', rows: ['ar' => 'علامة قديمة']);

        app(LanguageDefaultRebaseService::class)->rebase(from: 'en', to: 'ar');

        $this->assertSame('علامة قديمة', DB::table('brands')->where('id', $brandId)->value('name'));
        $this->assertSame('Old English brand', $this->row(type: self::BRAND, id: $brandId, locale: 'en', key: 'name'));

        app(LanguageDefaultRebaseService::class)->rebase(from: 'ar', to: 'en');

        $this->assertSame('Old English brand', DB::table('brands')->where('id', $brandId)->value('name'));
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $brandId = $this->brand(name: 'علامة', rows: ['ar' => 'علامة', 'bn' => 'ব্র্যান্ড']);
        $service = app(LanguageDefaultRebaseService::class);

        $service->rebase(from: 'ar', to: 'bn');
        $rowsAfterFirst = DB::table('translations')->where('translationable_type', self::BRAND)->where('translationable_id', $brandId)->count();
        $second = $service->rebase(from: 'ar', to: 'bn');

        $this->assertSame($rowsAfterFirst, DB::table('translations')->where('translationable_type', self::BRAND)->where('translationable_id', $brandId)->count());
        $this->assertSame(0, $second[self::BRAND]['updated']);
    }

    public function test_notification_messages_use_their_own_key(): void
    {
        $messageId = DB::table('notification_messages')->insertGetId(['user_type' => 'customer', 'key' => 'rebase_probe_message', 'message' => 'Order placed', 'status' => 1]);
        DB::table('translations')->insert(['translationable_type' => self::MESSAGE, 'translationable_id' => $messageId, 'locale' => 'ar', 'key' => 'rebase_probe_message', 'value' => 'تم الطلب']);

        app(LanguageDefaultRebaseService::class)->rebase(from: 'en', to: 'ar');

        $this->assertSame('تم الطلب', DB::table('notification_messages')->where('id', $messageId)->value('message'));
        $this->assertSame('Order placed', $this->row(type: self::MESSAGE, id: $messageId, locale: 'en', key: 'rebase_probe_message'));
    }

    private function brand(string $name, array $rows): int
    {
        $brandId = DB::table('brands')->insertGetId(['name' => $name, 'image' => 'def.png', 'status' => 1]);

        foreach ($rows as $locale => $value) {
            DB::table('translations')->insert(['translationable_type' => self::BRAND, 'translationable_id' => $brandId, 'locale' => $locale, 'key' => 'name', 'value' => $value]);
        }

        return $brandId;
    }

    private function row(string $type, int $id, string $locale, string $key): ?string
    {
        return DB::table('translations')->where(['translationable_type' => $type, 'translationable_id' => $id, 'locale' => $locale, 'key' => $key])->value('value');
    }
}

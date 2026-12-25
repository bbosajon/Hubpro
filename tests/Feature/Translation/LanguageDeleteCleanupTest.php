<?php

namespace Tests\Feature\Translation;

use App\Models\Category;
use App\Models\Translation;
use App\Services\New\Language\LanguageService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LanguageDeleteCleanupTest extends TestCase
{
    use DatabaseTransactions;

    private const REMOVED_LOCALE = 'zz';

    private const KEPT_LOCALE = 'zy';

    public function test_deleting_a_language_removes_its_translation_rows_from_every_store(): void
    {
        foreach ([self::REMOVED_LOCALE, self::KEPT_LOCALE] as $locale) {
            Translation::query()->create(['translationable_type' => Category::class, 'translationable_id' => 1, 'locale' => $locale, 'key' => 'name', 'value' => 'Name '.$locale]);

            if (Schema::hasTable('blog_translations')) {
                DB::table('blog_translations')->insert(['translation_type' => 'Modules\\Blog\\app\\Models\\BlogCategory', 'translation_id' => 1, 'locale' => $locale, 'key' => 'name', 'value' => 'Blog '.$locale, 'is_draft' => 0]);
            }
        }

        $remaining = app(LanguageService::class)->delete(
            id: self::REMOVED_LOCALE,
            languages: [
                ['id' => 1, 'name' => 'english', 'code' => 'en', 'status' => 1, 'default' => true],
                ['id' => 2, 'name' => 'removed', 'code' => self::REMOVED_LOCALE, 'status' => 1, 'default' => false],
            ],
        );

        $this->assertSame(['en'], array_column($remaining, 'code'));
        $this->assertSame(0, DB::table('translations')->where('locale', self::REMOVED_LOCALE)->count());
        $this->assertSame(1, DB::table('translations')->where('locale', self::KEPT_LOCALE)->count());

        if (Schema::hasTable('blog_translations')) {
            $this->assertSame(0, DB::table('blog_translations')->where('locale', self::REMOVED_LOCALE)->count());
            $this->assertSame(1, DB::table('blog_translations')->where('locale', self::KEPT_LOCALE)->count());
        }
    }
}

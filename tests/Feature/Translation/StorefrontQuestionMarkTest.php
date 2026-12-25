<?php

namespace Tests\Feature\Translation;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class StorefrontQuestionMarkTest extends TestCase
{
    private const THEME_ROOTS = ['resources/themes', 'Modules'];

    private const DOUBLED_QUESTION_MARK = '/translate\(\s*\'[^\']*\?\'\s*\)\s*\.\s*\'\s*\?\'/';

    public function test_no_storefront_question_gets_a_second_question_mark_appended(): void
    {
        $offenders = [];

        foreach (self::THEME_ROOTS as $root) {
            foreach (File::allFiles(base_path($root)) as $file) {
                if (! str_ends_with($file->getFilename(), '.blade.php')) {
                    continue;
                }

                if (preg_match(self::DOUBLED_QUESTION_MARK, $file->getContents()) === 1) {
                    $offenders[] = $file->getRelativePathname();
                }
            }
        }

        $this->assertSame([], $offenders);
    }

    public function test_the_aster_wishlist_remove_dialogs_end_with_one_question_mark(): void
    {
        $productDialog = file_get_contents(resource_path('themes/theme_aster/theme-views/partials/_wish-list-data.blade.php'));
        $clearAllDialog = file_get_contents(resource_path('themes/theme_aster/theme-views/partials/_account-wishlist-content.blade.php'));

        $this->assertStringContainsString("{{ translate('Clear this product from your wishlist permanently?') }}", $productDialog);
        $this->assertStringContainsString("{{ translate('Clear all products from your wishlist permanently?') }}", $clearAllDialog);
    }
}

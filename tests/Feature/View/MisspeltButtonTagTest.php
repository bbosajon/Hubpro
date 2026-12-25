<?php

namespace Tests\Feature\View;

use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

class MisspeltButtonTagTest extends TestCase
{
    private const SCANNED_DIRECTORIES = ['resources/views', 'resources/themes', 'Modules'];

    #[Test]
    public function no_blade_view_uses_a_misspelt_button_tag(): void
    {
        $offenders = [];

        foreach (self::SCANNED_DIRECTORIES as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($directory), RecursiveDirectoryIterator::SKIP_DOTS));

            foreach ($files as $file) {
                if (! str_ends_with($file->getFilename(), '.blade.php')) {
                    continue;
                }

                if (preg_match('#</?buton\b#i', (string) file_get_contents($file->getPathname())) === 1) {
                    $offenders[] = str_replace(base_path().'/', '', $file->getPathname());
                }
            }
        }

        $this->assertSame([], $offenders);
    }

    #[Test]
    public function the_order_details_edit_products_control_is_a_button_in_both_panels(): void
    {
        foreach (['resources/views/admin-views/order/order-details.blade.php', 'resources/views/vendor-views/order/order-details.blade.php'] as $view) {
            $source = (string) file_get_contents(base_path($view));

            $this->assertMatchesRegularExpression("#<button type=\"button\"[^>]*>\\s*<i class=\"fi fi-sr-pencil[^\"]*\"></i> \\{\\{ translate\\('Edit Products'\\) \\}\\}\\s*</button>#", $source, $view);
        }
    }
}

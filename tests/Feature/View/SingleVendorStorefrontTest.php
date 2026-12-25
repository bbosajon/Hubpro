<?php

namespace Tests\Feature\View;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SingleVendorStorefrontTest extends TestCase
{
    public static function shopBlocks(): array
    {
        return [
            'default product details shop card' => ['resources/themes/default/web-views/products/details.blade.php', "@if(\$product->added_by=='seller')"],
            'aster product details shop card' => ['resources/themes/theme_aster/theme-views/product/details.blade.php', "@if(\$product->added_by=='seller')\n                        @if(isset(\$product->seller->shop))"],
            'default quick view sold by link' => ['resources/themes/default/web-views/partials/_quick-view-data.blade.php', "<a href=\"{{ route('vendor-shop', ['slug' => \$productShopSlug]) }}\""],
            'aster quick view shop link' => ['resources/themes/theme_aster/theme-views/layouts/partials/modal/_quick-view-data.blade.php', "<a href=\"{{ route('vendor-shop', ['slug' => \$productShop['slug'] ?? '']) }}\""],
        ];
    }

    #[DataProvider('shopBlocks')]
    public function test_the_shop_block_is_shown_only_in_multi_vendor_mode(string $view, string $shopBlock): void
    {
        $source = (string) file_get_contents(base_path($view));
        $blockPosition = strpos($source, $shopBlock);

        $this->assertNotFalse($blockPosition, $view);

        $openConditions = $this->countMultiVendorConditionsOpenAt(source: substr($source, 0, $blockPosition));

        $this->assertGreaterThan(0, $openConditions, $view);
    }

    private function countMultiVendorConditionsOpenAt(string $source): int
    {
        preg_match_all('/@if\s*\(|@endif\b/', $source, $tokens, PREG_OFFSET_CAPTURE);

        $stack = [];

        foreach ($tokens[0] as [$token, $offset]) {
            if (str_starts_with($token, '@endif')) {
                array_pop($stack);

                continue;
            }

            $stack[] = str_contains(substr($source, $offset, 80), "business_mode') == 'multi'")
                || str_contains(substr($source, $offset, 80), "business_mode']=='multi'")
                || str_contains(substr($source, $offset, 80), "business_mode')=='multi'")
                || str_contains(substr($source, $offset, 80), "business_mode'] == 'multi'");
        }

        return count(array_filter($stack));
    }
}

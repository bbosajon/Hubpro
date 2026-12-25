<?php

namespace Tests\Feature\Translation;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StorefrontPromoLabelTranslationTest extends TestCase
{
    private const NON_ENGLISH_LOCALES = ['ar', 'bn', 'es', 'hi'];

    private const PROMO_LABELS = ['Happy Club', 'Free delivery'];

    private const ASTER_COUPON_PARTIALS = [
        'resources/themes/theme_aster/theme-views/partials/_main-banner.blade.php',
        'resources/themes/theme_aster/theme-views/partials/_find-what-you-need.blade.php',
    ];

    public static function locales(): array
    {
        return array_combine(self::NON_ENGLISH_LOCALES, array_map(fn (string $locale): array => [$locale], self::NON_ENGLISH_LOCALES));
    }

    #[DataProvider('locales')]
    public function test_the_storefront_promo_labels_are_translated_in_every_language(string $locale): void
    {
        $messages = include resource_path('lang/'.$locale.'/messages.php');

        foreach (self::PROMO_LABELS as $label) {
            $this->assertArrayHasKey($label, $messages, $locale.': '.$label);
            $this->assertNotSame(strtolower($label), strtolower(trim((string) $messages[$label])), $locale.': '.$label);
        }
    }

    public function test_the_aster_coupon_cards_print_the_free_delivery_label_through_a_literal_key(): void
    {
        foreach (self::ASTER_COUPON_PARTIALS as $path) {
            $source = (string) file_get_contents(base_path($path));

            $this->assertStringContainsString("{{ translate('Happy Club') }}", $source, $path);
            $this->assertStringContainsString("{{ translate('Free delivery') }}", $source, $path);
            $this->assertStringNotContainsString('translate($coupon->coupon_type)', $source, $path);
        }
    }
}

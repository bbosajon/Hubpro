<?php

namespace Tests\Unit\Analytics;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SingularCountTranslationTest extends TestCase
{
    private const LANGUAGE_PATH = __DIR__.'/../../../resources/lang/';

    private const KEYS = [
        'Across :count module' => [':count'],
        'Leading: :module (:count order)' => [':module', ':count'],
        'On :count order with tax' => [':count'],
        'On :count product' => [':count'],
        'Showing :total record' => [':total'],
        'Total units across :count physical product' => [':count'],
        'Units across :count product' => [':count'],
        'Choose a valid expense type' => [],
        'Choose added at checkout or included in price' => [],
        'Choose low or out of stock' => [],
        'Including free delivery you covered' => [],
        'Other tax' => [],
        'Total expense' => [],
        'This product has variations, so send the quantity of each variation' => [],
        'This product has no variations, so send the stock quantity' => [],
        'This product does not have that variation' => [],
    ];

    public static function languages(): array
    {
        return ['Arabic' => ['ar', true], 'Bengali' => ['bn', true], 'Spanish' => ['es', true], 'Hindi' => ['hi', true], 'English' => ['en', false], 'Base' => ['base', false]];
    }

    #[DataProvider('languages')]
    public function test_every_report_key_is_translated_and_keeps_its_placeholders(string $language, bool $isTranslated): void
    {
        $messages = require self::LANGUAGE_PATH.$language.'/messages.php';

        foreach (self::KEYS as $key => $placeholders) {
            $this->assertArrayHasKey($key, $messages);
            $isTranslated ? $this->assertNotSame($key, $messages[$key]) : $this->assertSame($key, $messages[$key]);

            foreach ($placeholders as $placeholder) {
                $this->assertStringContainsString($placeholder, $messages[$key]);
            }
        }
    }
}

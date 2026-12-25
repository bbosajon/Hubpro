<?php

namespace Tests\Feature\Translation;

use Tests\TestCase;

class LocaleKeyedValueTest extends TestCase
{
    private const REQUESTED_LANGUAGE = 'hi';

    private const PREVIOUS_DEFAULT_LANGUAGE = 'zz';

    public function test_the_requested_language_value_wins(): void
    {
        $this->assertSame('Hindi title', getLocaleKeyedValue(
            valuesByLocale: [self::REQUESTED_LANGUAGE => 'Hindi title', getSystemDefaultLanguage() => 'Default title'],
            locale: self::REQUESTED_LANGUAGE,
        ));
    }

    public function test_an_empty_requested_language_falls_back_to_the_system_default(): void
    {
        $systemDefault = getSystemDefaultLanguage();

        $this->assertSame('Default title', getLocaleKeyedValue(
            valuesByLocale: [self::REQUESTED_LANGUAGE => null, self::PREVIOUS_DEFAULT_LANGUAGE => 'Old title', $systemDefault => 'Default title'],
            locale: self::REQUESTED_LANGUAGE,
        ));
    }

    public function test_text_saved_under_a_previous_default_language_is_used_when_nothing_else_is_filled(): void
    {
        $this->assertSame('Old default title', getLocaleKeyedValue(
            valuesByLocale: [self::REQUESTED_LANGUAGE => '', getSystemDefaultLanguage() => null, self::PREVIOUS_DEFAULT_LANGUAGE => 'Old default title'],
            locale: self::REQUESTED_LANGUAGE,
        ));
    }

    public function test_all_empty_values_resolve_to_an_empty_string(): void
    {
        $this->assertSame('', getLocaleKeyedValue(
            valuesByLocale: [self::REQUESTED_LANGUAGE => null, self::PREVIOUS_DEFAULT_LANGUAGE => '  '],
            locale: self::REQUESTED_LANGUAGE,
        ));
        $this->assertSame('', getLocaleKeyedValue(valuesByLocale: [], locale: self::REQUESTED_LANGUAGE));
    }
}

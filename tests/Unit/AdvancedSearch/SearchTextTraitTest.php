<?php

namespace Tests\Unit\AdvancedSearch;

use App\Services\New\AdvancedSearch\AdvancedSearchRecordService;
use App\Traits\SearchTextTrait;
use IntlChar;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SearchTextTraitTest extends TestCase
{
    private const SEARCH_TEXT_LENGTH = 10000;

    private object $builder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->builder = new class
        {
            use SearchTextTrait {
                normalizeText as public;
                buildSearchText as public;
                getReferenceTokens as public;
                getKeywordLookupTerms as public;
                removeReservedMarkerWords as public;
                isReservedMarkerWord as public;
            }
        };
    }

    public function test_decomposed_and_composed_text_normalize_to_the_same_value(): void
    {
        $this->assertSame(
            $this->builder->normalizeText(text: "Caf\u{00E9}"),
            $this->builder->normalizeText(text: "Cafe\u{0301}"),
        );
        $this->assertSame(
            $this->builder->normalizeText(text: "\u{0995}\u{09CB}\u{09A1}"),
            $this->builder->normalizeText(text: "\u{0995}\u{09C7}\u{09BE}\u{09A1}"),
        );
    }

    public function test_invisible_characters_are_removed(): void
    {
        $this->assertSame('shirt', $this->builder->normalizeText(text: "\u{FEFF}sh\u{00AD}i\u{200B}r\u{2060}t"));
        $this->assertSame("\u{0995}\u{09CD}\u{09B7}", $this->builder->normalizeText(text: "\u{0995}\u{09CD}\u{200D}\u{09B7}"));
        $this->assertSame('میخواهم', $this->builder->normalizeText(text: "می\u{200C}خواهم"));
    }

    public static function digitsOfEveryScript(): array
    {
        return [
            'bengali' => ['৪৫১'],
            'arabic indic' => ['٤٥١'],
            'persian' => ['۴۵۱'],
            'devanagari' => ['४५१'],
            'fullwidth' => ['４５１'],
            'ascii' => ['451'],
        ];
    }

    #[DataProvider('digitsOfEveryScript')]
    public function test_decimal_digits_of_every_script_become_ascii(string $digits): void
    {
        $this->assertSame('451', $this->builder->normalizeText(text: $digits));
    }

    public function test_every_fallback_digit_block_starts_at_a_real_zero(): void
    {
        if (! class_exists(IntlChar::class)) {
            $this->markTestSkipped('The intl extension is not loaded.');
        }

        foreach (AdvancedSearchRecordService::FALLBACK_DIGIT_ZERO_CODE_POINTS as $zeroCodePoint) {
            foreach (range(0, 9) as $digit) {
                $this->assertSame($digit, IntlChar::charDigitValue($zeroCodePoint + $digit));
            }
        }
    }

    public function test_tags_are_stripped_and_whitespace_collapses_to_one_space(): void
    {
        $this->assertSame('blue shirt xl', $this->builder->normalizeText(text: "  <b>Blue</b>\t\n Shirt\u{00A0}\u{2003}XL  "));
    }

    public function test_the_code_form_drops_separators_from_a_reference_with_a_digit(): void
    {
        $this->assertSame(['zzcmir01000451'], $this->builder->getReferenceTokens(reference: 'MIR-01-000451'));
        $this->assertSame(['zzcsn6n390859'], $this->builder->getReferenceTokens(reference: 'SN6N 390859'));
        $this->assertSame(['zzcab12cd'], $this->builder->getReferenceTokens(reference: 'ab.12_cd'));
    }

    public function test_a_reference_without_a_digit_or_shaped_like_a_uri_yields_no_code_form(): void
    {
        $this->assertSame([], $this->builder->getReferenceTokens(reference: 'BLUE-SHIRT'));
        $this->assertSame([], $this->builder->getReferenceTokens(reference: 'admin/orders/list/2'));
        $this->assertSame([], $this->builder->getReferenceTokens(reference: '/vendor/products/1'));
        $this->assertSame([], $this->builder->getReferenceTokens(reference: ''));
    }

    public function test_a_phone_reference_yields_a_reversed_suffix_token(): void
    {
        $this->assertSame(['zzp448420001088'], $this->builder->getReferenceTokens(reference: '+880100024844'));
        $this->assertSame(['zzc0171234567', 'zzp7654321710'], $this->builder->getReferenceTokens(reference: '017-123 4567'));
        $this->assertSame(['zzp448420001088'], $this->builder->getReferenceTokens(reference: '+৮৮০১০০০২৪৮৪৪'));
    }

    public function test_a_short_number_yields_no_phone_suffix_token(): void
    {
        $this->assertSame(['zzc12345'], $this->builder->getReferenceTokens(reference: '12345'));
    }

    public function test_a_six_or_seven_digit_order_id_yields_no_phone_suffix_token(): void
    {
        $this->assertSame(['zzc100262'], $this->builder->getReferenceTokens(reference: '100262'));
        $this->assertSame(['zzc1002621'], $this->builder->getReferenceTokens(reference: '1002621'));
    }

    public function test_an_eight_digit_number_is_the_shortest_that_yields_a_phone_suffix_token(): void
    {
        $this->assertSame(AdvancedSearchRecordService::PHONE_MIN_INDEXED_DIGITS, strlen('12345678'));
        $this->assertSame(['zzc12345678', 'zzp87654321'], $this->builder->getReferenceTokens(reference: '12345678'));
    }

    public static function forgedMarkerValues(): array
    {
        return [
            'code' => ['Shirt zzc12345', 'shirt'],
            'phone' => ['zzp4484 phone', 'phone'],
            'upper case' => ['ZZC12345 code', 'code'],
            'glued by a dash' => ['blue-zzc12345', 'blue-'],
            'inside a word stays' => ['abczzc12345', 'abczzc12345'],
        ];
    }

    #[DataProvider('forgedMarkerValues')]
    public function test_a_user_value_cannot_forge_a_reserved_marker_token(string $value, string $indexedText): void
    {
        $this->assertSame('zzc100262 '.$indexedText, $this->builder->buildSearchText(values: [$value], tokens: ['zzc100262'], maxLength: self::SEARCH_TEXT_LENGTH));
    }

    public function test_reserved_marker_words_are_recognised_in_a_keyword(): void
    {
        foreach (['zzc', 'zzc4844', 'zzp4484'] as $word) {
            $this->assertTrue($this->builder->isReservedMarkerWord(word: $word), $word);
        }

        foreach (['zz', 'zzo1', 'zzshared', 'pizza', 'zzz', 'zztproducts'] as $word) {
            $this->assertFalse($this->builder->isReservedMarkerWord(word: $word), $word);
        }
    }

    public function test_a_phone_suffix_keyword_yields_a_code_and_a_phone_suffix_term(): void
    {
        $this->assertSame(
            [AdvancedSearchRecordService::TERM_CODE => 'zzc4844', AdvancedSearchRecordService::TERM_PHONE_SUFFIX => 'zzp4484'],
            $this->builder->getKeywordLookupTerms(keyword: '4844'),
        );
        $this->assertSame(
            [AdvancedSearchRecordService::TERM_CODE => 'zzc4844', AdvancedSearchRecordService::TERM_PHONE_SUFFIX => 'zzp4484'],
            $this->builder->getKeywordLookupTerms(keyword: '৪৮৪৪'),
        );
    }

    public function test_a_full_phone_keyword_yields_only_a_phone_suffix_term(): void
    {
        $this->assertSame(
            [AdvancedSearchRecordService::TERM_PHONE_SUFFIX => 'zzp448420001088'],
            $this->builder->getKeywordLookupTerms(keyword: '+880100024844'),
        );
        $this->assertSame(
            [AdvancedSearchRecordService::TERM_PHONE_SUFFIX => 'zzp448420001088'],
            $this->builder->getKeywordLookupTerms(keyword: '+880 1000-24844'),
        );
    }

    public function test_a_code_keyword_yields_only_a_code_term(): void
    {
        $this->assertSame([AdvancedSearchRecordService::TERM_CODE => 'zzcmir451'], $this->builder->getKeywordLookupTerms(keyword: 'MIR-451'));
    }

    public function test_a_code_keyword_typed_with_spaces_yields_the_same_code_term_as_its_reference(): void
    {
        $this->assertSame([AdvancedSearchRecordService::TERM_CODE => 'zzcsn6n390859'], $this->builder->getKeywordLookupTerms(keyword: 'SN6N 390859'));
        $this->assertSame($this->builder->getReferenceTokens(reference: 'MIR-01-000451'), array_values($this->builder->getKeywordLookupTerms(keyword: 'mir 01 000451')));
    }

    public function test_the_code_form_carries_the_code_marker_so_it_never_equals_a_plain_word(): void
    {
        $this->assertSame([AdvancedSearchRecordService::CODE_MARKER.'4844'], $this->builder->getReferenceTokens(reference: '4844'));
        $this->assertNotSame('4844', $this->builder->getKeywordLookupTerms(keyword: '4844')[AdvancedSearchRecordService::TERM_CODE]);
    }

    public function test_a_code_too_long_for_a_fulltext_token_with_its_marker_yields_no_code_form(): void
    {
        $longestCode = str_repeat('a', (int) config('search.fulltext_max_token_size') - strlen(AdvancedSearchRecordService::CODE_MARKER) - 1).'1';

        $this->assertSame([AdvancedSearchRecordService::CODE_MARKER.$longestCode], $this->builder->getReferenceTokens(reference: $longestCode));
        $this->assertSame([], $this->builder->getReferenceTokens(reference: $longestCode.'1'));
    }

    public function test_a_keyword_with_fewer_than_four_digits_yields_no_phone_suffix_term(): void
    {
        $this->assertSame([AdvancedSearchRecordService::TERM_CODE => 'zzc484'], $this->builder->getKeywordLookupTerms(keyword: '484'));
    }

    public function test_a_plain_word_yields_no_extra_terms(): void
    {
        $this->assertSame([], $this->builder->getKeywordLookupTerms(keyword: 'shirt'));
        $this->assertSame([], $this->builder->getKeywordLookupTerms(keyword: 'blue shirt'));
    }

    public function test_search_text_puts_tokens_first_so_truncation_keeps_them(): void
    {
        $searchText = $this->builder->buildSearchText(
            values: ['<b>Blue</b> Shirt', 'blue shirt', str_repeat('long ', 50)],
            tokens: ['zzc45', 'mir451', 'zzc45'],
            maxLength: 30,
        );

        $this->assertSame('zzc45 mir451 blue shirt long l', $searchText);
    }

    public function test_search_text_keeps_a_zero_value(): void
    {
        $this->assertSame('zzc100262 0', $this->builder->buildSearchText(values: ['0', ''], tokens: ['zzc100262'], maxLength: self::SEARCH_TEXT_LENGTH));
    }
}

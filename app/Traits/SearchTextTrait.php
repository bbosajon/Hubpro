<?php

namespace App\Traits;

use IntlChar;
use Normalizer;

trait SearchTextTrait
{
    public const CODE_MARKER = 'zzc';

    public const PHONE_SUFFIX_MARKER = 'zzp';

    public const SELLER_MARKER = 'zzs';

    public const TERM_CODE = 'code';

    public const TERM_PHONE_SUFFIX = 'phone_suffix';

    public const PHONE_MIN_INDEXED_DIGITS = 8;

    public const PHONE_SUFFIX_MIN_QUERY_DIGITS = 4;

    public const FALLBACK_DIGIT_ZERO_CODE_POINTS = [
        0x0660, 0x06F0, 0x07C0, 0x0966, 0x09E6, 0x0A66, 0x0AE6, 0x0B66, 0x0BE6, 0x0C66,
        0x0CE6, 0x0D66, 0x0DE6, 0x0E50, 0x0ED0, 0x0F20, 0x1040, 0x17E0, 0x1810, 0xFF10,
    ];

    private const DIGITS_PER_SCRIPT = 10;

    private const NOT_A_DIGIT = -1;

    private const SEARCH_WORD_SEPARATOR = ' ';

    private const INVISIBLE_CHARACTER_PATTERN = '/[\x{200B}\x{200C}\x{200D}\x{2060}\x{FEFF}\x{00AD}]/u';

    private const NON_ASCII_DIGIT_PATTERN = '/(?![0-9])\p{Nd}/u';

    private const WHITESPACE_RUN_PATTERN = '/[\s\p{Z}]+/u';

    private const RESERVED_MARKER_WORD_PATTERN = '/(?<![\p{L}\p{N}\p{M}_])zz[cp][\p{L}\p{N}\p{M}_]*/u';

    private const RESERVED_MARKER_KEYWORD_PATTERN = '/^(?:zz[cp]|zzs[0-9]*$)/u';

    private const CODE_SEPARATOR_PATTERN = '#[-/._ ]+#';

    private const CODE_CHARACTERS_PATTERN = '/^[\p{L}\p{M}0-9]+$/u';

    private const ASCII_DIGIT_PATTERN = '/[0-9]/';

    private const NON_DIGIT_PATTERN = '/[^0-9]/';

    private const PHONE_PATTERN = '/^\+?[0-9][0-9 -]*$/';

    private const URI_PATTERN = '#^(?:/|[\p{L}-]+/)|://#u';

    protected function normalizeText(string $text): string
    {
        $text = mb_strtolower(strip_tags($text));
        $text = $this->removeInvisibleCharacters(text: $text);
        $text = $this->composeUnicode(text: $text);
        $text = $this->convertDigitsToAscii(text: $text);

        return $this->collapseWhitespace(text: $text);
    }

    protected function buildSearchText(array $values, array $tokens, int $maxLength): string
    {
        $tokenText = implode(self::SEARCH_WORD_SEPARATOR, $this->withoutEmptyValues(values: $tokens));
        $valueText = implode(self::SEARCH_WORD_SEPARATOR, $this->withoutEmptyValues(
            values: array_map(fn (string $value): string => $this->removeReservedMarkerWords(text: $this->normalizeText(text: $value)), $values),
        ));

        return mb_substr(trim($tokenText.self::SEARCH_WORD_SEPARATOR.$valueText), 0, $maxLength);
    }

    protected function removeReservedMarkerWords(string $text): string
    {
        return $this->collapseWhitespace(text: preg_replace(self::RESERVED_MARKER_WORD_PATTERN, '', $text) ?? $text);
    }

    protected function isReservedMarkerWord(string $word): bool
    {
        return preg_match(self::RESERVED_MARKER_KEYWORD_PATTERN, $word) === 1;
    }

    protected function getReferenceTokens(string $reference): array
    {
        $normalizedReference = $this->normalizeText(text: $reference);

        return $this->withoutEmptyValues(values: [
            $this->makeCodeToken(normalizedText: $normalizedReference),
            $this->makePhoneSuffixToken(normalizedText: $normalizedReference, minimumDigits: self::PHONE_MIN_INDEXED_DIGITS),
        ]);
    }

    protected function getCodeTokens(array $codes): array
    {
        return $this->withoutEmptyValues(values: array_map(
            fn (string $code): ?string => $this->makeCodeToken(normalizedText: $this->normalizeText(text: $code)),
            $codes,
        ));
    }

    protected function getPhoneTokens(array $phones): array
    {
        $tokens = [];

        foreach ($phones as $phone) {
            array_push($tokens, ...$this->getReferenceTokens(reference: $phone));
        }

        return $this->withoutEmptyValues(values: $tokens);
    }

    protected function getKeywordLookupTerms(string $keyword): array
    {
        $normalizedKeyword = $this->normalizeText(text: $keyword);

        if (preg_match(self::ASCII_DIGIT_PATTERN, $normalizedKeyword) !== 1) {
            return [];
        }

        return array_filter(
            [
                self::TERM_CODE => $this->makeCodeToken(normalizedText: $normalizedKeyword),
                self::TERM_PHONE_SUFFIX => $this->makePhoneSuffixToken(normalizedText: $normalizedKeyword, minimumDigits: self::PHONE_SUFFIX_MIN_QUERY_DIGITS),
            ],
            fn (?string $term): bool => $term !== null,
        );
    }

    protected function getFulltextMinTokenSize(): int
    {
        return (int) config('search.fulltext_min_token_size');
    }

    protected function getFulltextMaxTokenSize(): int
    {
        return (int) config('search.fulltext_max_token_size');
    }

    private function removeInvisibleCharacters(string $text): string
    {
        return preg_replace(self::INVISIBLE_CHARACTER_PATTERN, '', $text) ?? $text;
    }

    private function composeUnicode(string $text): string
    {
        if (! class_exists(Normalizer::class)) {
            return $text;
        }

        $composedText = Normalizer::normalize($text, Normalizer::FORM_C);

        return is_string($composedText) ? $composedText : $text;
    }

    private function convertDigitsToAscii(string $text): string
    {
        return preg_replace_callback(self::NON_ASCII_DIGIT_PATTERN, function (array $match): string {
            $digitValue = $this->getDigitValue(codePoint: mb_ord($match[0]));

            return $digitValue === self::NOT_A_DIGIT ? $match[0] : (string) $digitValue;
        }, $text) ?? $text;
    }

    private function getDigitValue(int $codePoint): int
    {
        if (class_exists(IntlChar::class)) {
            return (int) IntlChar::charDigitValue($codePoint);
        }

        foreach (self::FALLBACK_DIGIT_ZERO_CODE_POINTS as $zeroCodePoint) {
            if ($codePoint >= $zeroCodePoint && $codePoint < $zeroCodePoint + self::DIGITS_PER_SCRIPT) {
                return $codePoint - $zeroCodePoint;
            }
        }

        return self::NOT_A_DIGIT;
    }

    private function collapseWhitespace(string $text): string
    {
        return trim(preg_replace(self::WHITESPACE_RUN_PATTERN, self::SEARCH_WORD_SEPARATOR, $text) ?? $text);
    }

    private function makeCodeToken(string $normalizedText): ?string
    {
        if ($normalizedText === '' || preg_match(self::URI_PATTERN, $normalizedText) === 1) {
            return null;
        }

        $code = (string) preg_replace(self::CODE_SEPARATOR_PATTERN, '', $normalizedText);
        $length = mb_strlen($code);

        if ($length < $this->getFulltextMinTokenSize()
            || $length + strlen(self::CODE_MARKER) > $this->getFulltextMaxTokenSize()
            || preg_match(self::CODE_CHARACTERS_PATTERN, $code) !== 1
            || preg_match(self::ASCII_DIGIT_PATTERN, $code) !== 1) {
            return null;
        }

        return self::CODE_MARKER.$code;
    }

    private function makePhoneSuffixToken(string $normalizedText, int $minimumDigits): ?string
    {
        if (preg_match(self::PHONE_PATTERN, $normalizedText) !== 1) {
            return null;
        }

        $digits = (string) preg_replace(self::NON_DIGIT_PATTERN, '', $normalizedText);

        if (strlen($digits) < $minimumDigits) {
            return null;
        }

        return substr(self::PHONE_SUFFIX_MARKER.strrev($digits), 0, $this->getFulltextMaxTokenSize());
    }

    private function withoutEmptyValues(array $values): array
    {
        return array_values(array_unique(array_filter(
            $values,
            fn (?string $value): bool => $value !== null && $value !== '',
        )));
    }
}

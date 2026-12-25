<?php

namespace App\Services\New\Language;

class TranslationPlaceholderResolver
{
    public const REASON_PLACEHOLDER_DROPPED = 'placeholder-dropped';

    public const REASON_PLACEHOLDER_AMBIGUOUS = 'placeholder-ambiguous';

    private const BROKEN_PLACEHOLDER_PATTERN = '/(?<colon>:)(?<gap>[ \x{00A0}]?)(?<word>\p{L}[\p{L}\p{M}\p{N}]*)/u';

    private const PLACEHOLDER_PATTERN = '/(?<![\p{L}\p{N}\p{M}:\/]):[A-Za-z][A-Za-z0-9]*/u';

    private const MINIMUM_STEM_LENGTH = 2;

    private const ARABIC_ARTICLE = 'ال';

    /** @return array{value: ?string, reason: ?string, missing: array<int, string>} */
    public function repair(string $key, string $value, array $dictionary = []): array
    {
        $missing = missingTranslationPlaceholders(key: $key, value: $value);

        if ($missing === []) {
            return ['value' => $value, 'reason' => null, 'missing' => []];
        }

        $spots = $this->brokenPlaceholderSpots(key: $key, value: $value);

        if ($spots === []) {
            return ['value' => null, 'reason' => self::REASON_PLACEHOLDER_DROPPED, 'missing' => $missing];
        }

        $assignments = $this->assignPlaceholders(key: $key, missing: $missing, spots: $spots, dictionary: $dictionary);

        if (count($assignments) !== count($missing)) {
            return ['value' => null, 'reason' => self::REASON_PLACEHOLDER_AMBIGUOUS, 'missing' => $missing];
        }

        $repaired = $this->applyAssignments(value: $value, spots: $spots, assignments: $assignments);

        if (! hasMatchingTranslationPlaceholders(key: $key, value: $repaired)) {
            return ['value' => null, 'reason' => self::REASON_PLACEHOLDER_AMBIGUOUS, 'missing' => $missing];
        }

        return ['value' => $repaired, 'reason' => null, 'missing' => $missing];
    }

    /** @return array<int, array{offset: int, length: int, word: string, glued: bool, attached: bool}> */
    private function brokenPlaceholderSpots(string $key, string $value): array
    {
        $keyPlaceholders = array_map('mb_strtolower', translationPlaceholders(text: $key));
        $keyHasLabelColon = (bool) preg_match('/(?<![\s:]):(?=\s|$)/u', (string) preg_replace(self::PLACEHOLDER_PATTERN, '', $key));

        preg_match_all(self::BROKEN_PLACEHOLDER_PATTERN, $value, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $spots = [];
        foreach ($matches as $match) {
            $offset = $match['colon'][1];
            $word = $match['word'][0];
            $preceding = substr($value, 0, $offset);
            $glued = preg_match('/[\p{L}\p{N}\p{M}]$/u', $preceding) === 1;
            $gapped = $match['gap'][0] !== '';
            $labelShaped = $glued && $gapped;

            if (in_array(mb_strtolower($word), $keyPlaceholders, true) || preg_match('/[\/:]$/', $preceding) === 1) {
                continue;
            }

            if ($labelShaped && $keyHasLabelColon) {
                continue;
            }

            $spots[] = [
                'offset' => $offset,
                'length' => strlen($match[0][0]),
                'word' => $word,
                'glued' => $glued,
                'attached' => ! $gapped,
            ];
        }

        return $spots;
    }

    /** @return array<int, array{placeholder: string, phrases: array<int, array<int, string>>}> */
    private function assignPlaceholders(string $key, array $missing, array $spots, array $dictionary): array
    {
        $candidates = [];
        $phrases = [];
        foreach ($missing as $placeholder) {
            $phrases[$placeholder] = $this->translationPhrases(english: $this->placeholderWords(placeholder: $placeholder), dictionary: $dictionary);
            $candidates[$placeholder] = array_keys(array_filter(
                $spots,
                fn (array $spot): bool => $this->wordMatchesPhrases(word: $spot['word'], phrases: $phrases[$placeholder]),
            ));
        }

        $assignments = [];
        do {
            $progressed = false;
            foreach ($candidates as $placeholder => $spotIndexes) {
                $open = array_values(array_diff($spotIndexes, array_keys($assignments)));

                if (count($open) === 1) {
                    $assignments[$open[0]] = ['placeholder' => $placeholder, 'phrases' => $phrases[$placeholder]];
                    unset($candidates[$placeholder]);
                    $progressed = true;
                }
            }
        } while ($progressed && $candidates !== []);

        if (count($candidates) !== 1) {
            return $assignments;
        }

        $claimedPhrases = $this->keyTextPhrases(key: $key, dictionary: $dictionary);
        $openAttachedSpots = array_values(array_filter(
            array_keys($spots),
            fn (int $index): bool => $spots[$index]['attached']
                && ! array_key_exists($index, $assignments)
                && ! $this->wordMatchesPhrases(word: $spots[$index]['word'], phrases: $claimedPhrases),
        ));

        if (count($openAttachedSpots) === 1) {
            $assignments[$openAttachedSpots[0]] = ['placeholder' => array_key_first($candidates), 'phrases' => []];
        }

        return $assignments;
    }

    private function applyAssignments(string $value, array $spots, array $assignments): string
    {
        krsort($assignments);

        foreach ($assignments as $index => $assignment) {
            $spot = $spots[$index];
            $length = $spot['length'] + $this->phraseTailLength(value: $value, offset: $spot['offset'] + $spot['length'], phrases: $assignment['phrases']);
            $replacement = ($spot['glued'] ? ' ' : '').':'.$assignment['placeholder'];
            $value = substr_replace($value, $replacement, $spot['offset'], $length);
        }

        return $value;
    }

    private function phraseTailLength(string $value, int $offset, array $phrases): int
    {
        $longest = 0;

        foreach ($phrases as $phrase) {
            $tail = substr($value, $offset);
            $consumed = 0;

            foreach (array_slice($phrase, 1) as $phraseWord) {
                if (! preg_match('/^(\s+)([\p{L}\p{M}\p{N}]+)/u', $tail, $next) || $this->comparableWord(word: $next[2]) !== $phraseWord) {
                    break;
                }

                $consumed += strlen($next[0]);
                $tail = substr($tail, strlen($next[0]));
            }

            $longest = max($longest, $consumed);
        }

        return $longest;
    }

    /** @return array<int, string> */
    private function placeholderWords(string $placeholder): array
    {
        $words = trim((string) preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', $placeholder));

        return array_values(array_unique([ucfirst(mb_strtolower($words)), ucfirst((string) preg_replace('/s$/', '', mb_strtolower($words)))]));
    }

    /** @return array<int, array<int, string>> */
    private function keyTextPhrases(string $key, array $dictionary): array
    {
        $text = (string) preg_replace(self::PLACEHOLDER_PATTERN, ' ', $key);
        preg_match_all('/[A-Za-z]+/', $text, $matches);

        $english = [];
        foreach ($matches[0] as $word) {
            $english[] = ucfirst(mb_strtolower($word));
            $english[] = ucfirst((string) preg_replace('/s$/', '', mb_strtolower($word)));
        }

        return $this->translationPhrases(english: array_values(array_unique($english)), dictionary: $dictionary);
    }

    /** @return array<int, array<int, string>> */
    private function translationPhrases(array $english, array $dictionary): array
    {
        $phrases = [];

        foreach ($english as $englishWord) {
            $translation = $dictionary[$englishWord] ?? null;

            if (! is_string($translation) || trim($translation) === '' || $translation === $englishWord) {
                continue;
            }

            $words = array_values(array_filter(array_map(
                fn (string $word): string => $this->comparableWord(word: $word),
                preg_split('/\s+/u', trim($translation)) ?: [],
            )));

            if ($words !== []) {
                $phrases[] = $words;
            }
        }

        return $phrases;
    }

    private function wordMatchesPhrases(string $word, array $phrases): bool
    {
        $word = $this->comparableWord(word: $word);

        foreach ($phrases as $phrase) {
            $first = $phrase[0];

            if ($word === $first
                || (mb_strlen($first) >= self::MINIMUM_STEM_LENGTH && str_starts_with($word, $first))
                || (mb_strlen($word) >= self::MINIMUM_STEM_LENGTH && str_starts_with($first, $word))) {
                return true;
            }
        }

        return false;
    }

    private function comparableWord(string $word): string
    {
        $word = mb_strtolower(trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '', $word)));

        if (mb_strlen($word) > mb_strlen(self::ARABIC_ARTICLE) + 1 && str_starts_with($word, self::ARABIC_ARTICLE)) {
            $word = mb_substr($word, mb_strlen(self::ARABIC_ARTICLE));
        }

        return $word;
    }
}

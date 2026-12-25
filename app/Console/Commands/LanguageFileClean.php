<?php

namespace App\Console\Commands;

use FilesystemIterator;
use Illuminate\Console\Command;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class LanguageFileClean extends Command
{
    protected $signature = 'lang:clean
                            {--fix : Write the cleaned files instead of only reporting}
                            {--with-data : Also remove keys that look like runtime data (demo emails, mock currency labels, keyboard mash)}
                            {--drop-translated-junk : Also remove junk-shaped keys that somebody translated by hand}
                            {--merge-variants : Also fold near-duplicate keys that differ only by "_" vs " " or stripped punctuation}
                            {--locale= : Restrict to a single locale directory}';

    protected $description = 'Report (or with --fix, remove) junk keys in the language files';

    public function handle(): int
    {
        return withLanguageFileLock(function (): int {
            $files = $this->targetFiles();

            if (empty($files)) {
                $this->error('No language files found under resources/lang.');

                return self::FAILURE;
            }

            $fix = (bool) $this->option('fix');
            $totalJunk = 0;
            $totalMerged = 0;
            $totalFolded = 0;
            $review = [];

            $variantMap = [];
            if ($this->option('merge-variants')) {
                $source = $files['en/messages.php'] ?? reset($files);
                $sourceKeys = include $source;
                if (is_array($sourceKeys)) {
                    $variantMap = $this->variantMap(array_keys($sourceKeys));
                    $this->info('Folding '.count($variantMap).' near-duplicate key(s) into their canonical form.');
                }
            }

            foreach ($files as $label => $path) {
                $original = include $path;
                if (! is_array($original)) {
                    $this->warn("$label: not a PHP array, skipped.");

                    continue;
                }

                $clean = [];
                $junk = [];
                $merged = 0;
                $folded = 0;
                $rescued = [];

                foreach ($original as $key => $value) {
                    $raw = (string) $key;

                    if (! isPersistableTranslationKey($raw)) {
                        if ($this->looksTranslated($raw, $value) && ! $this->option('drop-translated-junk')) {
                            $review[] = "$label  [translated, junk shape]  ".var_export($raw, true);
                            $clean[$raw] = $value;

                            continue;
                        }

                        $junk[] = $raw;

                        continue;
                    }

                    if (isset($variantMap[$raw])) {
                        $folded++;
                        if ($this->looksTranslated($raw, $value)) {
                            $rescued[$variantMap[$raw]][] = $value;
                        }

                        continue;
                    }

                    $trimmed = trim($raw, "_ \t\n\r\0\x0B");
                    if ($trimmed !== $raw && $trimmed !== '') {
                        $merged++;
                        if (array_key_exists($trimmed, $original) || isset($clean[$trimmed])) {
                            continue;
                        }
                        $clean[$trimmed] = is_string($value) ? trim($value) : $value;

                        continue;
                    }

                    if ($reason = $this->dataShapeReason($raw)) {
                        $review[] = "$label  [$reason]  ".var_export($raw, true);
                        if ($this->option('with-data')) {
                            $junk[] = $raw;

                            continue;
                        }
                    }

                    $clean[$raw] = $value;
                }

                foreach ($rescued as $survivor => $candidates) {
                    if (! array_key_exists($survivor, $clean) || ! $this->looksTranslated($survivor, $clean[$survivor])) {
                        $clean[$survivor] = $candidates[0];
                    }
                }

                $totalJunk += count($junk);
                $totalMerged += $merged;
                $totalFolded += $folded;

                $this->line(sprintf(
                    '%-26s %6d keys  junk %-4d merged %-4d folded %-4d %s',
                    $label,
                    count($original),
                    count($junk),
                    $merged,
                    $folded,
                    $fix && (count($junk) || $merged || $folded) ? '-> cleaned' : ''
                ));

                foreach (array_slice($junk, 0, 15) as $one) {
                    $this->line('    - '.var_export($one, true));
                }
                if (count($junk) > 15) {
                    $this->line('    ... and '.(count($junk) - 15).' more');
                }

                if ($fix && (count($junk) || $merged || $folded)) {
                    writeLanguageFileContents(path: $path, contents: $this->renderLanguageFile($clean));
                }
            }

            if (! empty($review)) {
                $this->newLine();
                $this->warn('Looks like runtime data — review by hand, not removed automatically:');
                foreach (array_slice($review, 0, 40) as $one) {
                    $this->line('    '.$one);
                }
                if (count($review) > 40) {
                    $this->line('    ... and '.(count($review) - 40).' more');
                }
            }

            $this->newLine();
            $this->info($fix
                ? "Cleaned: removed {$totalJunk} junk key(s), merged {$totalMerged} untrimmed key(s), folded {$totalFolded} duplicate variant(s)."
                : "Found {$totalJunk} junk key(s), {$totalMerged} untrimmed key(s) and {$totalFolded} duplicate variant(s). Re-run with --fix to apply.");

            return self::SUCCESS;
        });
    }

    private function renderLanguageFile(array $messages): string
    {
        $lines = "<?php\n\nreturn [\n";
        foreach ($messages as $key => $value) {
            $lines .= "    '".str_replace(['\\', "'"], ['\\\\', "\\'"], (string) $key)."' => '"
                .str_replace(['\\', "'"], ['\\\\', "\\'"], (string) $value)."',\n";
        }

        return $lines."];\n";
    }

    private function looksTranslated(string $key, $value): bool
    {
        if (! is_string($value) || trim($value) === '') {
            return false;
        }

        $auto = ucfirst(str_replace('_', ' ', removeSpecialCharacters($key)));

        return $value !== $key && $value !== $auto && trim($value) !== trim($auto);
    }

    private function renderedForm(string $key): string
    {
        return trim(preg_replace('/\s+/u', ' ', str_replace('_', ' ', $key)));
    }

    private function canonicalForm(string $key): string
    {
        $text = str_replace('_', ' ', $key);
        $text = str_ireplace(["'", '"', ',', ';', '<', '>', '?', '“', '”'], ' ', $text);

        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /** @return array<string,true> */
    private function referencedKeys(): array
    {
        static $keys = null;
        if ($keys !== null) {
            return $keys;
        }

        $keys = [];
        foreach (['resources/views', 'resources/themes', 'app', 'Modules', 'routes'] as $dir) {
            $root = base_path($dir);
            if (! is_dir($root)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if (! $file->isFile() || ! str_ends_with($file->getPathname(), '.php')) {
                    continue;
                }
                if (str_contains($file->getPathname(), '/node_modules/')
                    || str_starts_with($file->getPathname(), base_path('vendor').'/')
                    || str_starts_with($file->getPathname(), base_path('storage').'/')) {
                    continue;
                }

                $source = file_get_contents($file->getPathname());
                if ($source === false || ! str_contains($source, 'translate(')) {
                    continue;
                }

                if (! preg_match_all('/\btranslate\s*\(\s*([\'"])((?:\\\\.|(?!\1).)*)\1/s', $source, $matches, PREG_SET_ORDER)) {
                    continue;
                }

                foreach ($matches as $match) {
                    $literal = trim(stripcslashes($match[2]));
                    if (str_starts_with($literal, 'messages.')) {
                        $literal = substr($literal, 9);
                    }
                    $keys[$literal] = true;
                    $keys[str_replace(' ', '_', str_replace('"', '', $literal))] = true;
                }
            }
        }

        return $keys;
    }

    /** @return array<string,string> */
    private function variantMap(array $keys): array
    {
        $referenced = $this->referencedKeys();
        $groups = [];

        foreach ($keys as $key) {
            $groups[$this->canonicalForm((string) $key)][] = (string) $key;
        }

        $map = [];

        foreach ($groups as $group) {
            if (count($group) < 2) {
                continue;
            }

            $inCode = array_values(array_filter($group, fn ($key) => isset($referenced[$key])));

            if (count($inCode) > 1) {
                foreach ($group as $key) {
                    if (isset($referenced[$key])) {
                        continue;
                    }
                    foreach ($inCode as $live) {
                        if ($this->renderedForm($key) === $this->renderedForm($live)) {
                            $map[$key] = $live;
                            break;
                        }
                    }
                }

                continue;
            }

            if (count($inCode) === 1) {
                $keep = $inCode[0];
            } else {
                usort($group, function ($a, $b) {
                    $underscoresA = substr_count($a, '_');
                    $underscoresB = substr_count($b, '_');
                    if ($underscoresA !== $underscoresB) {
                        return $underscoresA <=> $underscoresB;
                    }

                    return mb_strlen($b) <=> mb_strlen($a);
                });
                $keep = $group[0];
            }

            foreach ($group as $key) {
                if ($key !== $keep) {
                    $map[$key] = $keep;
                }
            }
        }

        return $map;
    }

    /** @return array<string,string> */
    private function targetFiles(): array
    {
        $only = $this->option('locale');
        $found = [];

        foreach (glob(base_path('resources/lang/*'), GLOB_ONLYDIR) as $dir) {
            $locale = basename($dir);
            if ($only && $locale !== $only) {
                continue;
            }

            foreach (['messages.php', 'new-messages.php'] as $file) {
                if (is_file("$dir/$file")) {
                    $found["$locale/$file"] = "$dir/$file";
                }
            }
        }

        return $found;
    }

    private function dataShapeReason(string $key): ?string
    {
        if (! isset($this->referencedKeys()[$key])
            && (preg_match('/\.(jpe?g|png|gif|webp|svg|pdf|docx?|xlsx?|csv|zip|mp4|mp3)\b/i', $key)
                || preg_match('/\d+\s*[xX×]\s*\d+/u', $key)
                || preg_match('/\d+\s*:\s*\d+/', $key)
                || preg_match('/\d/', $key))) {
            return 'data-number';
        }

        if (preg_match('/[\x{00E2}\x{00C3}\x{00C2}]/u', $key)) {
            return 'mojibake';
        }

        $isExample = (bool) preg_match('/^\s*(ex|e\.g|example|for ex)[\s_:.]/i', $key);

        if (! $isExample && preg_match('/[\w.+-]+@[\w-]+\.[\w.]{2,}/', $key)) {
            return 'email';
        }

        if (mb_strlen($key) <= 45 && preg_match('/[$€£¥₹৳]\s*[\d,]+(\.\d+)?/u', $key)) {
            return 'currency';
        }

        $mash = 0;
        foreach (preg_split('/[\s_]+/', $key, -1, PREG_SPLIT_NO_EMPTY) as $token) {
            $token = preg_replace('/[^A-Za-z]/', '', $token);
            if (strlen($token) < 5 || preg_match('/[aeiou]/i', $token)) {
                continue;
            }
            if (count(array_unique(str_split(strtolower($token)))) === 1) {
                continue;
            }
            $mash++;
        }

        return $mash >= 2 ? 'keyboard-mash' : null;
    }
}

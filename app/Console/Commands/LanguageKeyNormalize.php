<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class LanguageKeyNormalize extends Command
{
    protected $signature = 'lang:normalize-keys
                            {--fix : Write the migrated files instead of only reporting}
                            {--locale= : Restrict to a single locale directory}';

    protected $description = 'Rewrite translation keys as English source text with spaces instead of underscores';

    public function handle(): int
    {
        return withLanguageFileLock(function (): int {
            $files = $this->targetFiles();

            if (empty($files)) {
                $this->error('No language files found under resources/lang.');

                return self::FAILURE;
            }

            $fix = (bool) $this->option('fix');
            $totalRenamed = 0;
            $totalMerged = 0;

            foreach ($files as $label => $path) {
                $original = include $path;
                if (! is_array($original)) {
                    $this->warn("$label: not a PHP array, skipped.");

                    continue;
                }

                $migrated = [];
                $renamed = 0;
                $merged = 0;

                foreach ($original as $key => $value) {
                    $raw = (string) $key;
                    $canonical = normalizeTranslationKey($raw);

                    if ($canonical === '') {
                        continue;
                    }

                    $value = $this->migrateValue($raw, $canonical, $value);

                    if ($canonical !== $raw) {
                        $renamed++;
                    }

                    if (! array_key_exists($canonical, $migrated)) {
                        $migrated[$canonical] = ['key' => $raw, 'value' => $value];

                        continue;
                    }

                    $merged++;
                    if ($this->winner($canonical, $migrated[$canonical], ['key' => $raw, 'value' => $value])['key'] === $raw) {
                        $migrated[$canonical] = ['key' => $raw, 'value' => $value];
                    }
                }

                $totalRenamed += $renamed;
                $totalMerged += $merged;

                $this->line(sprintf(
                    '%-24s %6d keys -> %6d  renamed %-6d merged %-4d %s',
                    $label,
                    count($original),
                    count($migrated),
                    $renamed,
                    $merged,
                    $fix && $renamed ? '-> written' : ''
                ));

                if ($fix && $renamed) {
                    $contents = "<?php\n\nreturn [\n";
                    foreach ($migrated as $key => $entry) {
                        $contents .= '    '.exportLanguageFileEntry((string) $key, (string) $entry['value']);
                    }
                    writeLanguageFileContents(path: $path, contents: $contents."];\n");
                }
            }

            $this->newLine();
            $this->info($fix
                ? "Migrated: renamed {$totalRenamed} key(s), merged {$totalMerged} duplicate(s)."
                : "Would rename {$totalRenamed} key(s) and merge {$totalMerged} duplicate(s). Re-run with --fix to apply.");

            return self::SUCCESS;
        });
    }

    private function migrateValue(string $oldKey, string $canonical, $value): string
    {
        if (! is_string($value) || trim($value) === '' || $value === $oldKey) {
            return $canonical;
        }

        return $value;
    }

    private function looksTranslated(string $key, $value): bool
    {
        if (! is_string($value) || trim($value) === '') {
            return false;
        }

        $auto = ucfirst(str_replace('_', ' ', removeSpecialCharacters($key)));

        return $value !== $key && trim($value) !== trim($auto);
    }

    /**
     * @param  array{key: string, value: string}  $current
     * @param  array{key: string, value: string}  $candidate
     * @return array{key: string, value: string}
     */
    private function winner(string $canonical, array $current, array $candidate): array
    {
        $currentIsReal = $this->looksTranslated($current['key'], $current['value']);
        $candidateIsReal = $this->looksTranslated($candidate['key'], $candidate['value']);

        if ($currentIsReal !== $candidateIsReal) {
            return $candidateIsReal ? $candidate : $current;
        }

        $currentIsClean = $current['key'] === trim($current['key'], '_ ');
        $candidateIsClean = $candidate['key'] === trim($candidate['key'], '_ ');

        if ($currentIsClean !== $candidateIsClean) {
            return $candidateIsClean ? $candidate : $current;
        }

        return mb_strlen($candidate['value']) > mb_strlen($current['value']) ? $candidate : $current;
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
}

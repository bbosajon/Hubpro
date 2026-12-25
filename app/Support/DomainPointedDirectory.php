<?php

namespace App\Support;

use Dotenv\Dotenv;

class DomainPointedDirectory
{
    public const ROOT = 'root';

    public const PUBLIC = 'public';

    private const DIRECTORIES = [self::ROOT, self::PUBLIC];

    private const ENVIRONMENT_KEY = 'DOMAIN_POINTED_DIRECTORY';

    private const RECORD_FILE = '/bootstrap/cache/domain_pointed_directory.php';

    public static function getConsoleDirectory(string $basePath, ?string $runtimeValue): string
    {
        if ($runtimeValue !== null && $runtimeValue !== '') {
            return $runtimeValue;
        }

        return self::getRecordedDirectory(basePath: $basePath)
            ?? self::getEnvironmentFileDirectory(basePath: $basePath)
            ?? self::PUBLIC;
    }

    public static function recordWebDirectory(string $basePath, string $directory): bool
    {
        if (! in_array($directory, self::DIRECTORIES, true)) {
            return false;
        }

        $recordFile = $basePath.self::RECORD_FILE;
        $recordContent = self::getRecordContent(directory: $directory);

        if (is_file($recordFile) && @file_get_contents($recordFile) === $recordContent) {
            return false;
        }

        $temporaryFile = $recordFile.'.'.bin2hex(random_bytes(4)).'.tmp';

        if (@file_put_contents($temporaryFile, $recordContent) === false) {
            return false;
        }

        if (! @rename($temporaryFile, $recordFile)) {
            @unlink($temporaryFile);

            return false;
        }

        return true;
    }

    private static function getRecordedDirectory(string $basePath): ?string
    {
        $recordFile = $basePath.self::RECORD_FILE;
        $recordContent = is_file($recordFile) ? @file_get_contents($recordFile) : false;

        foreach (self::DIRECTORIES as $directory) {
            if ($recordContent === self::getRecordContent(directory: $directory)) {
                return $directory;
            }
        }

        return null;
    }

    private static function getRecordContent(string $directory): string
    {
        return "<?php\n\nreturn '".$directory."';\n";
    }

    private static function getEnvironmentFileDirectory(string $basePath): ?string
    {
        $environmentFile = $basePath.'/.env';
        $environmentValues = is_file($environmentFile) ? Dotenv::parse((string) file_get_contents($environmentFile)) : [];
        $directory = $environmentValues[self::ENVIRONMENT_KEY] ?? '';

        return $directory !== '' ? $directory : null;
    }
}

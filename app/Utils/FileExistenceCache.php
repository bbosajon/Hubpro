<?php

namespace App\Utils;

use Exception;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

class FileExistenceCache
{
    private static array $memo = [];

    private static ?array $index = null;

    private static bool $indexLoaded = false;

    private static ?int $manifestMtime = null;

    private static bool $refreshChecked = false;

    public static function exists(string $disk, string $path): bool
    {
        $memoKey = $disk.':'.$path;
        if (array_key_exists($memoKey, self::$memo)) {
            return self::$memo[$memoKey];
        }
        if ($disk === 'public' && self::indexAvailable() && self::indexHas($path)) {
            return self::$memo[$memoKey] = true;
        }

        $remote = self::isRemoteDisk($disk);
        if ($remote && Cache::get(self::cacheKey($disk, $path)) === true) {
            return self::$memo[$memoKey] = true;
        }

        try {
            $exists = Storage::disk($disk)->exists($path);
        } catch (Exception $exception) {
            $exists = false;
        }

        if ($remote && $exists) {
            Cache::put(self::cacheKey($disk, $path), true, STORAGE_FILE_EXISTS_CACHE_TTL);
        }

        return self::$memo[$memoKey] = $exists;
    }

    public static function remember(string $disk, string $path): void
    {
        self::$memo[$disk.':'.$path] = true;

        if ($disk !== 'public') {
            return;
        }
        self::loadIndex();
        if (self::$index !== null) {
            self::$index[$path] = true;
        }
    }

    public static function forget(string $disk, string $path): void
    {
        unset(self::$memo[$disk.':'.$path]);
        Cache::forget(self::cacheKey($disk, $path));

        if ($disk !== 'public') {
            return;
        }
        self::loadIndex();
        if (self::$index !== null) {
            unset(self::$index[$path]);
        }
    }

    public static function manifestPath(): string
    {
        return base_path('bootstrap/cache/storage_files.php');
    }

    public static function rebuild(): int
    {
        $root = storage_path('app/public');
        $entries = [];

        if (is_dir($root)) {
            foreach (File::allFiles($root) as $file) {
                $relative = str_replace('\\', '/', $file->getRelativePathname());
                $entries[$relative] = true;
            }
        }

        $export = var_export($entries, true);
        $contents = "<?php\n\nreturn ".$export.";\n";
        $manifest = self::manifestPath();
        $temp = $manifest.'.'.getmypid().'.tmp';
        File::put($temp, $contents);
        rename($temp, $manifest);

        if (function_exists('opcache_invalidate')) {
            opcache_invalidate($manifest, true);
        }

        self::$index = $entries;
        self::$indexLoaded = true;

        return count($entries);
    }

    private static function isRemoteDisk(string $disk): bool
    {
        return config("filesystems.disks.$disk.driver", 'local') !== 'local';
    }

    private static function cacheKey(string $disk, string $path): string
    {
        return 'file_exists:'.$disk.':'.md5($path);
    }

    private static function indexAvailable(): bool
    {
        self::loadIndex();
        self::maybeScheduleRefresh();

        return self::$index !== null;
    }

    private static function indexHas(string $relativePath): bool
    {
        self::loadIndex();

        return self::$index !== null && isset(self::$index[$relativePath]);
    }

    private static function loadIndex(): void
    {
        if (self::$indexLoaded) {
            return;
        }
        self::$indexLoaded = true;

        $manifest = self::manifestPath();
        if (is_file($manifest)) {
            $data = require $manifest;
            self::$index = is_array($data) ? $data : null;
            self::$manifestMtime = @filemtime($manifest) ?: null;
        } else {
            self::$index = null;
            self::$manifestMtime = null;
        }
    }

    private static function maybeScheduleRefresh(): void
    {
        if (self::$refreshChecked) {
            return;
        }
        self::$refreshChecked = true;

        if (self::$manifestMtime !== null) {
            return;
        }

        $app = function_exists('app') ? app() : null;
        if ($app && method_exists($app, 'terminating')) {
            $app->terminating(fn () => self::refreshWithLock());
        }
    }

    private static function refreshWithLock(): void
    {
        $lockPath = self::manifestPath().'.lock';
        $handle = @fopen($lockPath, 'c');
        if (! $handle) {
            return;
        }

        try {
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                $manifest = self::manifestPath();
                if (! is_file($manifest)) {
                    self::rebuild();
                }
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }
}

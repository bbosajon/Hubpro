<?php

namespace App\Services\New;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Utils\ImageManager;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

class FileManagerService
{
    public const STORAGE_PUBLIC = 'public';

    public const STORAGE_S3 = 's3';

    private const ROOT_FOLDER = 'public';

    private const RECENT_FILE_LIMIT = 10;

    private const SKIPPED_FILE_PREFIXES = ['__MACOSX/', '.DS_Store', 'Thumbs.db'];

    private const ARCHIVE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico', 'pdf'];

    private const IMAGE_UPLOAD_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    private const SIZE_UNITS = ['B', 'KB', 'MB', 'GB', 'TB'];

    private const SHORT_NAME_HEAD_LENGTH = 15;

    private const SHORT_NAME_TAIL_LENGTH = 8;

    private const RECENT_FILES_CACHE_KEY = 'files.recent';

    private const FOLDER_SIZES_CACHE_KEY = 'files.folder-sizes';

    /** @return array{files: array<int, array<string, mixed>>, folders: array<int, array<string, mixed>>} */
    public function getAllFilesWithInfo(string $targetFolder, string $storage = self::STORAGE_PUBLIC): array
    {
        $path = $targetFolder === self::ROOT_FOLDER ? '/' : $targetFolder;
        $files = array_map(
            fn (string $file): array => $this->fileInfo(file: $file, storage: $storage),
            $this->visibleFiles(path: $path, storage: $storage),
        );

        usort($files, fn ($first, $second) => strcmp($first['name'], $second['name']));

        return [
            'files' => $files,
            'folders' => $this->foldersWithInfo(path: $path, storage: $storage),
        ];
    }

    public function getFolderTotalSize(string $targetFolder, string $storage = self::STORAGE_PUBLIC): string
    {
        $path = $targetFolder === self::ROOT_FOLDER ? '/' : $targetFolder;

        return AppCache::remember(
            group: CacheGroup::CONTENT,
            key: self::FOLDER_SIZES_CACHE_KEY,
            params: ['disk' => $storage, 'path' => $path],
            build: function () use ($path, $storage): string {
                $disk = Storage::disk($storage);
                $totalBytes = 0;
                foreach ($disk->allFiles($path) as $file) {
                    if ($this->shouldSkip(basename($file))) {
                        continue;
                    }
                    $totalBytes += $disk->size($file);
                }

                return $this->formatSize(bytes: $totalBytes);
            },
        );
    }

    /** @return array<int, array<string, mixed>> */
    public function getRecentFiles(string $storage = self::STORAGE_PUBLIC): array
    {
        return AppCache::remember(
            group: CacheGroup::CONTENT,
            key: self::RECENT_FILES_CACHE_KEY,
            params: ['disk' => $storage],
            build: function () use ($storage): array {
                $disk = Storage::disk($storage);
                $paths = $disk->allFiles('/');

                usort($paths, fn ($first, $second) => $disk->lastModified($second) - $disk->lastModified($first));

                $files = [];
                foreach (array_slice($paths, 0, self::RECENT_FILE_LIMIT) as $file) {
                    if ($this->shouldSkip(basename($file))) {
                        continue;
                    }

                    $files[] = $this->fileInfo(file: $file, storage: $storage) + [
                        'last_modified' => Carbon::parse(date('Y-m-d H:i:s', $disk->lastModified($file))),
                    ];
                }

                return $files;
            },
        );
    }

    /** @return array<int, array{name: string, path: string, decode_path: string}> */
    public function getFileManagerBreadcrumb(string $path): array
    {
        $segments = explode('/', trim($path, '/'));
        $segments = in_array(self::ROOT_FOLDER, $segments) ? $segments : [self::ROOT_FOLDER, ...$segments];

        $breadcrumb = [];
        $relativePath = '';

        foreach ($segments as $segment) {
            if ($segment === self::ROOT_FOLDER) {
                $decodePath = '/';
                $relativePath = '';
            } else {
                $relativePath .= ($relativePath === '' ? '' : '/').$segment;
                $decodePath = $relativePath;
            }

            if ($decodePath === '') {
                continue;
            }

            $breadcrumb[] = [
                'name' => $segment === self::ROOT_FOLDER
                    ? (getDefaultLanguage() === 'en' ? 'Public' : translate('Main'))
                    : ucwords(str_replace(['-', '_'], ' ', $segment)),
                'path' => base64_encode($decodePath),
                'decode_path' => $decodePath,
            ];
        }

        return $breadcrumb;
    }

    /** @param  array<int, UploadedFile>  $images */
    public function uploadImages(array $images, string $path, string $storage): void
    {
        $directory = $this->normalizeDirectory(path: $path);

        if ($directory === null) {
            return;
        }

        foreach ($images as $image) {
            $extension = ImageManager::resolveExtension(file: $image);

            if (! in_array($extension, self::IMAGE_UPLOAD_EXTENSIONS, true)) {
                continue;
            }

            $baseName = Str::slug(pathinfo($image->getClientOriginalName(), PATHINFO_FILENAME));
            $name = ($baseName !== '' ? $baseName : uniqid()).'.'.$extension;

            if ($storage === self::STORAGE_S3) {
                Storage::disk(self::STORAGE_S3)->putFileAs($directory, $image, $name);

                continue;
            }

            Storage::disk(self::STORAGE_PUBLIC)->put(
                $directory === self::ROOT_FOLDER ? $name : $directory.'/'.$name,
                file_get_contents($image),
            );
        }

        AppCache::forgetGroup(CacheGroup::CONTENT);
    }

    public function uploadArchive(UploadedFile $file, string $path, string $storage): int
    {
        $skipped = $storage === self::STORAGE_S3
            ? $this->extractArchiveToS3(file: $file, path: $path)
            : $this->extractArchiveToPublicDisk(file: $file, path: $path);

        AppCache::forgetGroup(CacheGroup::CONTENT);

        return $skipped;
    }

    private function extractArchiveToS3(UploadedFile $file, string $path): int
    {
        $zip = new ZipArchive;
        $skipped = 0;

        if ($zip->open($file->path()) !== true) {
            return $skipped;
        }

        $disk = Storage::disk(self::STORAGE_S3);
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entryName = $zip->statIndex($index)['name'];

            if (! $entryName || $this->shouldSkip($entryName)) {
                $skipped++;

                continue;
            }

            $storedName = Carbon::now()->toDateString().'-'.uniqid().'.'.pathinfo($entryName, PATHINFO_EXTENSION);
            $disk->put($path.'/'.$storedName, $zip->getFromIndex($index), self::STORAGE_PUBLIC);
        }

        $zip->close();

        return $skipped;
    }

    private function extractArchiveToPublicDisk(UploadedFile $file, string $path): int
    {
        $directory = $this->normalizeDirectory(path: $path);

        if ($directory === null) {
            return 0;
        }

        $zip = new ZipArchive;

        if ($zip->open($file->path()) !== true) {
            return 0;
        }

        $publicRoot = realpath(storage_path('app/public'));
        $destination = $directory === self::ROOT_FOLDER ? $publicRoot : $publicRoot.'/'.$directory;
        $skipped = 0;

        if (! $this->isSafeDestination(path: $destination, root: $publicRoot)) {
            $total = $zip->numFiles;
            $zip->close();

            return $total;
        }

        File::ensureDirectoryExists($destination);

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entryName = (string) $zip->getNameIndex($index);

            if (str_ends_with($entryName, '/')) {
                continue;
            }

            $destinationPath = $destination.'/'.$entryName;

            if (! $this->isExtractableEntry($entryName) || ! $this->isSafeDestination(path: $destinationPath, root: $publicRoot)) {
                $skipped++;

                continue;
            }

            File::ensureDirectoryExists(dirname($destinationPath));

            if (! $this->isInsideDirectory(path: dirname($destinationPath), root: $publicRoot)) {
                $skipped++;

                continue;
            }

            File::put($destinationPath, (string) $zip->getFromIndex($index));
            touch($destinationPath);
        }

        $zip->close();

        return $skipped;
    }

    private function isSafeDestination(string $path, string $root): bool
    {
        if (is_link($path)) {
            return false;
        }

        $existing = dirname($path);

        while (! file_exists($existing) && ! is_link($existing)) {
            $existing = dirname($existing);
        }

        for ($current = $existing; strlen($current) >= strlen($root); $current = dirname($current)) {
            if (is_link($current)) {
                return false;
            }

            if ($current === $root) {
                break;
            }
        }

        return $this->isInsideDirectory(path: $existing, root: $root);
    }

    private function normalizeDirectory(string $path): ?string
    {
        $normalized = trim(str_replace('\\', '/', $path), '/');
        $segments = explode('/', $normalized);

        if (str_contains($path, "\0") || in_array('..', $segments, true) || str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $normalized) === 1) {
            return null;
        }

        return $normalized === '' ? self::ROOT_FOLDER : $normalized;
    }

    private function isInsideDirectory(string $path, string $root): bool
    {
        $resolved = realpath($path);

        return $resolved !== false && ($resolved === $root || str_starts_with($resolved, $root.DIRECTORY_SEPARATOR));
    }

    private function isExtractableEntry(string $entryName): bool
    {
        if ($entryName === '' || str_ends_with($entryName, '/') || str_contains($entryName, "\0") || str_contains($entryName, '\\')) {
            return false;
        }

        $segments = explode('/', $entryName);

        if (str_starts_with($entryName, '/') || in_array('..', $segments, true) || in_array('', $segments, true)) {
            return false;
        }

        foreach ($segments as $segment) {
            if (str_starts_with($segment, '.')) {
                return false;
            }
        }

        if ($this->shouldSkip($entryName)) {
            return false;
        }

        return in_array(strtolower(pathinfo($entryName, PATHINFO_EXTENSION)), self::ARCHIVE_EXTENSIONS, true);
    }

    /** @return array<int, array<string, mixed>> */
    private function foldersWithInfo(string $path, string $storage): array
    {
        $disk = Storage::disk($storage);
        $folders = [];

        foreach ($disk->directories($path) as $folder) {
            $segments = explode('/', $folder);
            $folderName = end($segments);

            $folders[] = [
                'name' => str_ireplace(
                    ['\'', '"', ',', ';', '<', '>', '?', '“', '”', '_', '-'],
                    ' ',
                    preg_replace('/\s\s+/', ' ', $folderName),
                ),
                'path' => $folder,
                'encodePath' => base64_encode($folder),
                'lastPath' => str_replace($folderName, '', $folder),
                'type' => 'Folder',
                'totalFiles' => count($this->visibleFiles(path: $folder, storage: $storage)),
                'size' => $this->getFolderTotalSize(targetFolder: $folder, storage: $storage),
                'totalFolders' => count($disk->directories($folder)),
            ];
        }

        usort($folders, fn ($first, $second) => strcmp($first['name'], $second['name']));

        return $folders;
    }

    /** @return array<int, string> */
    private function visibleFiles(string $path, string $storage): array
    {
        return array_filter(
            Storage::disk($storage)->files($path),
            fn (string $file): bool => basename($file) !== '' && ! $this->shouldSkip(basename($file)),
        );
    }

    /** @return array<string, mixed> */
    private function fileInfo(string $file, string $storage): array
    {
        $disk = Storage::disk($storage);
        $segments = explode('/', $file);
        $name = end($segments);
        $sizeInBytes = $disk->size($file);

        return [
            'name' => $name,
            'short_name' => strlen($name) <= self::SHORT_NAME_HEAD_LENGTH + self::SHORT_NAME_TAIL_LENGTH
                ? $name
                : substr($name, 0, self::SHORT_NAME_HEAD_LENGTH).'.....'.substr($name, -self::SHORT_NAME_TAIL_LENGTH),
            'driver' => $storage,
            'path' => $file,
            'db_path' => $file,
            'encodePath' => Crypt::encryptString($file),
            'type' => explode('/', $disk->mimeType($file))[0],
            'size' => $this->formatSize(bytes: $sizeInBytes),
            'sizeInInteger' => $sizeInBytes,
            'extension' => pathinfo($file, PATHINFO_EXTENSION),
        ];
    }

    private function formatSize(float|int $bytes): string
    {
        $unitIndex = 0;
        while ($bytes >= 1024 && $unitIndex < count(self::SIZE_UNITS) - 1) {
            $bytes /= 1024;
            $unitIndex++;
        }

        return round($bytes, 2).' '.self::SIZE_UNITS[$unitIndex];
    }

    private function shouldSkip(string $fileName): bool
    {
        foreach (self::SKIPPED_FILE_PREFIXES as $skipped) {
            if (str_starts_with($fileName, $skipped)) {
                return true;
            }
        }

        return false;
    }
}

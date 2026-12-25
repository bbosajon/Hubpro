<?php

namespace App\Traits;

use App\Enums\CacheGroup;
use App\Exceptions\DigitalFileNotStoredException;
use App\Services\Cache\AppCache;
use App\Utils\DigitalFileStorage;
use App\Utils\FileExistenceCache;
use App\Utils\ImageManager;
use Carbon\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\ImageManager as InterventionImageManager;

trait FileManagerTrait
{
    private const MAX_ENCODED_IMAGE_SIDE = 16383;

    protected function upload(string $dir, string $format, $image = null, ?bool $allowSvg = null): string
    {
        $storage = config('filesystems.storage_default') ?? 'public';
        if (! is_null($image)) {
            if (! $this->checkFileExists($dir)['status']) {
                Storage::disk($storage)->makeDirectory($dir);
            }

            ImageManager::rejectUnallowedVector(file: $image, allowSvg: $allowSvg);

            $detectedExtension = ImageManager::isVectorImage($image) ? 'svg' : ImageManager::resolveExtension(file: $image);
            $isOriginalImage = in_array($detectedExtension, ['gif', 'svg'], true);
            if ($isOriginalImage) {
                $imageName = Carbon::now()->toDateString().'-'.uniqid().'.'.$detectedExtension;
                $contents = $detectedExtension === 'svg' ? ImageManager::sanitizedSvgContents(file: $image) : file_get_contents($image);
                Storage::disk($storage)->put($dir.$imageName, $contents);
            } else {
                if (in_array(request()->ip(), ['127.0.0.1', '::1']) && ! (imagetypes() & IMG_WEBP) || config('app.debug') && ! (imagetypes() & IMG_WEBP)) {
                    $format = 'png';
                }
                $imageWebp = InterventionImageManager::gd()->read($image)
                    ->scaleDown(width: self::MAX_ENCODED_IMAGE_SIDE, height: self::MAX_ENCODED_IMAGE_SIDE)
                    ->encodeByExtension($format);
                $imageName = Carbon::now()->toDateString().'-'.uniqid().'.'.$format;
                Storage::disk($storage)->put($dir.$imageName, (string) $imageWebp);
            }
        } else {
            $imageName = 'def.png';
        }

        if ($storage === 'public' && $imageName !== 'def.png') {
            FileExistenceCache::remember(disk: $storage, path: $dir.$imageName);
        }

        AppCache::forgetGroup(CacheGroup::CONTENT);

        return $imageName;
    }

    public function fileUpload(string $dir, string $format, $file = null): string
    {
        $storage = config('filesystems.storage_default') ?? 'public';

        if (! is_null($file) && ImageManager::isDigitalProductDirectory(dir: $dir)) {
            $fileName = Carbon::now()->toDateString().'-'.uniqid().'.'.ImageManager::resolveDigitalExtension(file: $file, requestedExtension: $format);
            if (DigitalFileStorage::store(fileName: $fileName, contents: (string) file_get_contents($file)) === null) {
                throw new DigitalFileNotStoredException(DigitalFileStorage::REASON_NOT_STORED);
            }

            return $fileName;
        }

        if (! is_null($file)) {
            $extension = ImageManager::resolveExtension(file: $file, requestedExtension: $format);
            $fileName = Carbon::now()->toDateString().'-'.uniqid().'.'.$extension;
            if (! $this->checkFileExists($dir)['status']) {
                Storage::disk($storage)->makeDirectory($dir);
            }
            if ($file) {
                Storage::disk($storage)->put($dir.$fileName, file_get_contents($file));
                if ($storage === 'public') {
                    FileExistenceCache::remember(disk: $storage, path: $dir.$fileName);
                }
            }
        } else {
            $fileName = 'def.png';
        }

        return $fileName;
    }

    public function update(string $dir, $oldImage, string $format, $image, string $fileType = 'image'): string
    {
        $stored = $fileType == 'file' ? $this->fileUpload($dir, $format, $image) : $this->upload($dir, $format, $image);

        if (ImageManager::isDigitalProductDirectory(dir: $dir)) {
            if ($oldImage !== $stored) {
                DigitalFileStorage::delete(fileName: $oldImage);
            }

            return $stored;
        }

        $fileInfo = $this->checkFileExists(filePath: $dir.$oldImage);
        if ($fileInfo['status'] && $oldImage !== $stored) {
            Storage::disk($fileInfo['disk'])->delete($dir.$oldImage);
            FileExistenceCache::forget(disk: $fileInfo['disk'], path: $dir.$oldImage);
        }

        return $stored;
    }

    protected function duplicateStoredFile(string $dir, string $fileName): ?string
    {
        $sourceInfo = $this->checkFileExists(filePath: $dir.$fileName);

        if (! $sourceInfo['status']) {
            return null;
        }

        $storage = config('filesystems.storage_default') ?? 'public';
        $extension = pathinfo($fileName, PATHINFO_EXTENSION) ?: 'png';
        $duplicateName = Carbon::now()->toDateString().'-'.uniqid().'.'.$extension;

        if (! $this->checkFileExists(filePath: $dir)['status']) {
            Storage::disk($storage)->makeDirectory($dir);
        }

        Storage::disk($storage)->put($dir.$duplicateName, Storage::disk($sourceInfo['disk'])->get($dir.$fileName));

        if ($storage === 'public') {
            FileExistenceCache::remember(disk: $storage, path: $dir.$duplicateName);
        }

        AppCache::forgetGroup(CacheGroup::CONTENT);

        return $duplicateName;
    }

    protected function delete(string $filePath): array
    {
        if (ImageManager::isDigitalProductDirectory(dir: $filePath)) {
            DigitalFileStorage::delete(fileName: basename($filePath));
        } else {
            $this->deleteFromPublicStorage(filePath: $filePath);
        }
        AppCache::forgetGroup(CacheGroup::CONTENT);

        return [
            'success' => 1,
            'message' => translate('Removed successfully'),
        ];
    }

    private function deleteFromPublicStorage(string $filePath): void
    {
        $fileInfo = $this->checkFileExists(filePath: $filePath);

        if ($fileInfo['status']) {
            Storage::disk($fileInfo['disk'])->delete($filePath);
            FileExistenceCache::forget(disk: $fileInfo['disk'], path: $filePath);
        }
    }

    public function setStorageConnectionEnvironment(): void
    {
        $storageConnectionType = getWebConfig(name: 'storage_connection_type') ?? 'public';
        Config::set('filesystems.storage_default', $storageConnectionType);
        $storageConnectionS3Credential = getWebConfig(name: 'storage_connection_s3_credential');
        if ($storageConnectionType == 's3' && ! empty($storageConnectionS3Credential)) {
            Config::set('filesystems.disks.'.$storageConnectionType, $storageConnectionS3Credential);
        }
    }

    private function checkFileExists(string $filePath): array
    {
        if (Storage::disk('public')->exists($filePath)) {
            return [
                'status' => true,
                'disk' => 'public',
            ];
        } elseif (config('filesystems.storage_default') == 's3' && Storage::disk('s3')->exists($filePath)) {
            return [
                'status' => true,
                'disk' => 's3',
            ];
        } else {
            return [
                'status' => false,
                'disk' => config('filesystems.storage_default') ?? 'public',
            ];
        }
    }
}

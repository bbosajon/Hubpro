<?php

namespace App\Utils;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class DigitalFileStorage
{
    public const DIRECTORY = 'product/digital-product/';

    public const TYPE_PUBLIC = 'public';

    public const TYPE_S3 = 's3';

    public const TYPE_PRIVATE = 'private';

    public const TYPE_PRIVATE_S3 = 's3_private';

    public const PRIVATE_TYPES = [self::TYPE_PRIVATE, self::TYPE_PRIVATE_S3];

    public const PUBLIC_TYPES = [self::TYPE_PUBLIC, self::TYPE_S3];

    public const LINK_LIFETIME_MINUTES = 5;

    public const ORDER_FILE_ROUTE = 'digital-product-download-file';

    public const PRODUCT_FILE_ROUTE = 'digital-product-file';

    public const MOVE_MOVED = 'moved';

    public const MOVE_ALREADY_PRIVATE = 'already_private';

    public const MOVE_FAILED = 'failed';

    public const REASON_NOT_STORED = 'digital_file_not_stored';

    private const PRIVATE_DISK = 'digital';

    private const EXISTENCE_MEMO_PREFIX = 'digital-file-exists:';

    private const STORAGE_KEY_AFTER_SELL = 'digital_file_after_sell';

    private const DIGITAL_TYPE_READY_PRODUCT = 'ready_product';

    public static function uploadType(): string
    {
        return self::usesS3() ? self::TYPE_PRIVATE_S3 : self::TYPE_PRIVATE;
    }

    public static function privateTypeFor(?string $type): string
    {
        return $type === self::TYPE_S3 || $type === self::TYPE_PRIVATE_S3 ? self::TYPE_PRIVATE_S3 : self::TYPE_PRIVATE;
    }

    public static function disk(string $type): Filesystem
    {
        return match ($type) {
            self::TYPE_PRIVATE => Storage::disk(self::PRIVATE_DISK),
            self::TYPE_PRIVATE_S3 => self::privateS3Disk(),
            self::TYPE_S3 => Storage::disk('s3'),
            default => Storage::disk('public'),
        };
    }

    private static function privateS3Disk(): Filesystem
    {
        $filesystem = app('filesystem');
        $filesystem->disk('s3');

        return $filesystem->build([
            ...(array) config('filesystems.disks.s3'),
            'driver' => 's3',
            'visibility' => 'private',
            'root' => (string) config('filesystems.digital_private_s3_root'),
            'throw' => false,
        ]);
    }

    public static function store(string $fileName, string $contents): ?string
    {
        $type = self::uploadType();
        $isStored = self::disk($type)->put(self::DIRECTORY.$fileName, $contents, ['visibility' => 'private']);
        self::forgetExistence(type: $type, path: self::DIRECTORY.$fileName);

        return $isStored ? $type : null;
    }

    public static function locate(?string $fileName, ?string $type): ?array
    {
        if (blank($fileName)) {
            return null;
        }

        $path = self::DIRECTORY.$fileName;

        foreach (self::candidateTypes($type) as $candidate) {
            if (self::exists(type: $candidate, path: $path)) {
                return ['name' => $fileName, 'type' => $candidate, 'path' => $path];
            }
        }

        return null;
    }

    public static function describe(?string $fileName, ?string $type): array
    {
        return [
            'key' => $fileName,
            'path' => null,
            'status' => self::locate(fileName: $fileName, type: $type) === null ? 404 : 200,
        ];
    }

    public static function download(array $located, ?string $downloadName = null): StreamedResponse
    {
        return self::disk($located['type'])->download($located['path'], $downloadName ?? $located['name']);
    }

    public static function delete(?string $fileName): void
    {
        foreach (self::candidateTypes(type: null) as $candidate) {
            if (filled($fileName) && self::disk($candidate)->exists(self::DIRECTORY.$fileName)) {
                self::disk($candidate)->delete(self::DIRECTORY.$fileName);
                self::forgetExistence(type: $candidate, path: self::DIRECTORY.$fileName);
            }
        }
    }

    public static function orderDetailFile(Model $orderDetail): ?array
    {
        $productDetails = json_decode((string) $orderDetail['product_details'], true) ?: [];

        if (($productDetails['digital_product_type'] ?? null) === self::DIGITAL_TYPE_READY_PRODUCT && filled($productDetails['digital_file_ready'] ?? null)) {
            return self::locate(fileName: $productDetails['digital_file_ready'], type: $productDetails['storage_path'] ?? null);
        }

        return self::locate(fileName: $orderDetail['digital_file_after_sell'], type: self::afterSellType(orderDetail: $orderDetail));
    }

    public static function afterSellType(Model $orderDetail): ?string
    {
        return $orderDetail->storage?->firstWhere('key', self::STORAGE_KEY_AFTER_SELL)?->value;
    }

    public static function orderFileLink(int|string $orderDetailId, bool $isPreview = false): string
    {
        return URL::temporarySignedRoute(
            self::ORDER_FILE_ROUTE,
            now()->addMinutes(self::LINK_LIFETIME_MINUTES),
            ['id' => $orderDetailId] + ($isPreview ? ['preview' => 1] : []),
        );
    }

    public static function orderDetailFileLink(Model $orderDetail, bool $isPreview = false): ?string
    {
        return self::orderDetailFile(orderDetail: $orderDetail) === null ? null : self::orderFileLink(orderDetailId: $orderDetail['id'], isPreview: $isPreview);
    }

    public static function productFileLink(int|string $productId, ?int $variationId = null): string
    {
        return URL::temporarySignedRoute(
            self::PRODUCT_FILE_ROUTE,
            now()->addMinutes(self::LINK_LIFETIME_MINUTES),
            ['id' => $productId] + ($variationId === null ? [] : ['variation' => $variationId]),
        );
    }

    public static function moveToPrivate(string $path, string $sourceType): string
    {
        $source = self::disk($sourceType);
        $targetType = self::privateTypeFor(type: $sourceType);
        $target = self::disk($targetType);

        if (! $source->exists($path)) {
            return $target->exists($path) ? self::MOVE_ALREADY_PRIVATE : self::MOVE_FAILED;
        }

        if (! self::isSameFile(source: $source, target: $target, path: $path, sourceType: $sourceType) && ! self::copyStream(source: $source, target: $target, path: $path)) {
            return self::MOVE_FAILED;
        }

        if (! self::isSameFile(source: $source, target: $target, path: $path, sourceType: $sourceType)) {
            return self::MOVE_FAILED;
        }

        if (! $source->delete($path)) {
            return self::MOVE_FAILED;
        }

        self::forgetExistence(type: $sourceType, path: $path);
        self::forgetExistence(type: $targetType, path: $path);

        return self::MOVE_MOVED;
    }

    private static function copyStream(Filesystem $source, Filesystem $target, string $path): bool
    {
        $stream = $source->readStream($path);

        if (! is_resource($stream)) {
            return false;
        }

        try {
            return (bool) $target->writeStream($path, $stream, ['visibility' => 'private']);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private static function isSameFile(Filesystem $source, Filesystem $target, string $path, string $sourceType): bool
    {
        if (! $target->exists($path) || $target->size($path) !== $source->size($path)) {
            return false;
        }

        return $sourceType !== self::TYPE_PUBLIC || $target->checksum($path) === $source->checksum($path);
    }

    public static function publicFiles(string $sourceType): array
    {
        return array_values(array_filter(
            self::disk($sourceType)->files(rtrim(self::DIRECTORY, '/')),
            static fn (string $path): bool => basename($path) !== '.gitignore',
        ));
    }

    public static function sourceTypesToMove(): array
    {
        return self::usesS3() ? self::PUBLIC_TYPES : [self::TYPE_PUBLIC];
    }

    private static function candidateTypes(?string $type): array
    {
        $candidates = [$type, self::TYPE_PRIVATE, self::TYPE_PUBLIC];

        if (self::usesS3()) {
            $candidates = [$type, self::TYPE_PRIVATE_S3, self::TYPE_S3, self::TYPE_PRIVATE, self::TYPE_PUBLIC];
        }

        return array_values(array_unique(array_filter(
            $candidates,
            static fn (?string $candidate): bool => $candidate !== null && (self::usesS3() || ! in_array($candidate, [self::TYPE_S3, self::TYPE_PRIVATE_S3], true)),
        )));
    }

    private static function exists(string $type, string $path): bool
    {
        return RequestMemo::remember(
            key: self::EXISTENCE_MEMO_PREFIX.$type.':'.$path,
            resolver: fn (): bool => self::disk($type)->exists($path),
        );
    }

    private static function forgetExistence(string $type, string $path): void
    {
        RequestMemo::forget(key: self::EXISTENCE_MEMO_PREFIX.$type.':'.$path);
        FileExistenceCache::forget(disk: $type, path: $path);
    }

    private static function usesS3(): bool
    {
        return config('filesystems.storage_default') === self::TYPE_S3;
    }
}

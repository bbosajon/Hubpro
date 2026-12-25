<?php

namespace App\Utils;

use App\Enums\GlobalConstant;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Intervention\Image\ImageManager as InterventionImageManager;
use Symfony\Component\HttpFoundation\File\File as SymfonyFile;
use Symfony\Component\Mime\MimeTypes;

class ImageManager
{
    private const SVG_EXTENSION = 'svg';

    private const FALLBACK_EXTENSION = 'bin';

    private const EXTRA_STORED_EXTENSIONS = ['gz', 'ppt', 'pptx', 'odt', 'ods', 'epub', 'wav', 'ogg', 'oga', 'qt', '7z', 'aac', 'm4a'];

    private const DANGEROUS_EXTENSIONS = ['phtml', 'phar', 'htm', 'html', 'xhtml', 'svg', 'js', 'mjs', 'xml', 'shtml', 'cgi', 'pl', 'py', 'sh', 'exe', 'bat'];

    private const DIGITAL_PRODUCT_DIRECTORY = 'digital-product';

    private const SVG_REMOVED_ELEMENTS = ['script', 'foreignobject', 'iframe', 'object', 'embed', 'audio', 'video', 'canvas', 'handler', 'listener'];

    public static function isDigitalProductDirectory(string $dir): bool
    {
        return str_contains($dir, self::DIGITAL_PRODUCT_DIRECTORY);
    }

    public static function resolveDigitalExtension(mixed $file, ?string $requestedExtension = null): string
    {
        $requested = strtolower((string) ($requestedExtension ?? ($file instanceof UploadedFile ? $file->getClientOriginalExtension() : '')));

        if ($requested === '' || preg_match('/^[a-z0-9]{1,10}$/', $requested) !== 1) {
            return self::FALLBACK_EXTENSION;
        }

        if (str_starts_with($requested, 'php') || in_array($requested, self::DANGEROUS_EXTENSIONS, true)) {
            return self::FALLBACK_EXTENSION;
        }

        return $requested;
    }

    public static function mayUploadSvg(): bool
    {
        $routeName = (string) request()->route()?->getName();

        return str_starts_with($routeName, 'admin.')
            && auth('admin')->check()
            && (int) auth('admin')->user()?->admin_role_id === 1;
    }

    public static function sanitizedSvgContents(mixed $file): string
    {
        $document = new \DOMDocument;
        $contents = (string) file_get_contents($file);
        $previous = libxml_use_internal_errors(true);
        $loaded = ! str_contains(strtolower($contents), '<!entity') && $document->loadXML($contents, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded || $document->documentElement === null || strtolower($document->documentElement->localName) !== 'svg') {
            throw ValidationException::withMessages(['image' => translate('SVG images are not allowed')]);
        }

        $xpath = new \DOMXPath($document);

        foreach (iterator_to_array($xpath->query('//*')) as $element) {
            if ($element->parentNode === null) {
                continue;
            }

            if (in_array(strtolower($element->localName), self::SVG_REMOVED_ELEMENTS, true)) {
                $element->parentNode->removeChild($element);

                continue;
            }

            foreach (iterator_to_array($element->attributes) as $attribute) {
                $name = strtolower($attribute->nodeName);
                $value = strtolower(preg_replace('/[\s\x00-\x1f]+/', '', $attribute->nodeValue));
                $isLink = $name === 'href' || str_ends_with($name, ':href');

                if (str_starts_with($name, 'on') || ($isLink && ! str_starts_with($value, '#') && ! str_starts_with($value, 'data:image/')) || str_contains($value, 'javascript:')) {
                    $element->removeAttributeNode($attribute);
                }
            }
        }

        return (string) $document->saveXML($document->documentElement);
    }

    public static function resolveExtension(mixed $file, ?string $requestedExtension = null): string
    {
        $allowed = self::storedExtensions();

        if (! $file instanceof SymfonyFile) {
            $requested = strtolower((string) $requestedExtension);

            return in_array($requested, $allowed, true) ? $requested : self::FALLBACK_EXTENSION;
        }

        $detected = MimeTypes::getDefault()->getExtensions((string) $file->getMimeType());
        $requested = strtolower((string) ($requestedExtension ?? ($file instanceof UploadedFile ? $file->getClientOriginalExtension() : $file->getExtension())));
        $extension = in_array($requested, $detected, true) ? $requested : ($detected[0] ?? null);

        return in_array($extension, $allowed, true) ? $extension : self::FALLBACK_EXTENSION;
    }

    public static function isVectorImage(mixed $file): bool
    {
        if (! $file instanceof SymfonyFile) {
            return false;
        }

        $clientExtension = $file instanceof UploadedFile ? strtolower($file->getClientOriginalExtension()) : '';

        return $clientExtension === self::SVG_EXTENSION
            || in_array(self::SVG_EXTENSION, MimeTypes::getDefault()->getExtensions((string) $file->getMimeType()), true);
    }

    public static function rejectUnallowedVector(mixed $file, ?bool $allowSvg): void
    {
        if (! self::isVectorImage($file)) {
            return;
        }

        if ($allowSvg ?? self::mayUploadSvg()) {
            return;
        }

        throw ValidationException::withMessages([
            'image' => translate('SVG images are not allowed'),
        ]);
    }

    private static function storedExtensions(): array
    {
        $listed = array_map(
            fn (string $extension): string => ltrim($extension, '.'),
            [...GlobalConstant::DOCUMENT_EXTENSION, ...GlobalConstant::MEDIA_EXTENSION]
        );

        return array_values(array_unique([...$listed, ...self::EXTRA_STORED_EXTENSIONS]));
    }

    public static function upload(string $dir, string $format, $image, $file_type = 'image', ?bool $allowSvg = null): string
    {
        $storage = config('filesystems.storage_default') ?? 'public';
        if ($image != null) {
            if (! Storage::disk($storage)->exists($dir)) {
                Storage::disk($storage)->makeDirectory($dir);
            }

            self::rejectUnallowedVector(file: $image, allowSvg: $allowSvg);

            $detectedExtension = self::isVectorImage($image) ? self::SVG_EXTENSION : self::resolveExtension(file: $image);

            if (in_array($detectedExtension, ['gif', self::SVG_EXTENSION], true)) {
                $imageName = Carbon::now()->toDateString().'-'.uniqid().'.'.$detectedExtension;
                $contents = $detectedExtension === self::SVG_EXTENSION ? self::sanitizedSvgContents(file: $image) : file_get_contents($image);
                Storage::disk($storage)->put($dir.$imageName, $contents);
            } else {
                if (in_array(request()->ip(), ['127.0.0.1', '::1']) && ! (imagetypes() & IMG_WEBP) || config('app.debug') && ! (imagetypes() & IMG_WEBP)) {
                    $format = 'png';
                }
                $decoded = InterventionImageManager::gd()->read($image);
                $imageWebp = $format === 'png'
                    ? $decoded->encodeByExtension($format)
                    : $decoded->encodeByExtension($format, quality: 85);
                $imageName = Carbon::now()->toDateString().'-'.uniqid().'.'.$format;
                Storage::disk($storage)->put($dir.$imageName, (string) $imageWebp);
            }
        } else {
            $imageName = 'def.webp';
        }
        if ($storage === 'public' && $imageName !== 'def.webp') {
            FileExistenceCache::remember(disk: $storage, path: $dir.$imageName);
        }

        return $imageName;
    }

    public static function file_upload(string $dir, string $format, $file = null): string
    {
        $storage = config('filesystems.storage_default') ?? 'public';
        if ($file != null) {
            $extension = self::isDigitalProductDirectory(dir: $dir)
                ? self::resolveDigitalExtension(file: $file, requestedExtension: $format)
                : self::resolveExtension(file: $file, requestedExtension: $format);
            $fileName = Carbon::now()->toDateString().'-'.uniqid().'.'.$extension;
            if (! Storage::disk($storage)->exists($dir)) {
                Storage::disk($storage)->makeDirectory($dir);
            }
            Storage::disk($storage)->put($dir.$fileName, file_get_contents($file));
            if ($storage === 'public') {
                FileExistenceCache::remember(disk: $storage, path: $dir.$fileName);
            }
        } else {
            $fileName = 'def.png';
        }

        return $fileName;
    }

    public static function update(string $dir, $old_image, string $format, $image, $file_type = 'image'): string
    {
        $stored = $file_type == 'file' ? ImageManager::file_upload($dir, $format, $image) : ImageManager::upload($dir, $format, $image);

        $fileInfo = self::checkFileExists(filePath: $dir.$old_image);
        if ($fileInfo['status'] && $old_image !== $stored) {
            Storage::disk($fileInfo['disk'])->delete($dir.$old_image);
            FileExistenceCache::forget(disk: $fileInfo['disk'], path: $dir.$old_image);
        }

        return $stored;
    }

    public static function delete($full_path): array
    {
        $fileInfo = self::checkFileExists(filePath: $full_path);
        if ($fileInfo['status']) {
            Storage::disk($fileInfo['disk'])->delete($full_path);
            FileExistenceCache::forget(disk: $fileInfo['disk'], path: $full_path);
        }

        return [
            'success' => 1,
            'message' => 'Removed successfully !',
        ];

    }

    public static function checkFileExists(string $filePath): array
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

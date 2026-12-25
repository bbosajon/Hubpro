<?php

namespace App\Traits;

use App\Enums\GlobalConstant;
use App\Utils\FileManagerLogic;
use App\Utils\ImageManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

trait AttachmentStorageTrait
{
    use FileManagerTrait {
        update as private updateFile;
        delete as private deleteFile;
    }

    protected function storeImageAttachment(UploadedFile $file, string $directory): array
    {
        $fileName = $this->upload(dir: $directory, format: 'webp', image: $file);
        $storage = $this->storageDisk();
        $disk = Storage::disk($storage);
        $path = rtrim($directory, '/').'/'.$fileName;

        return [
            'file_name' => $fileName,
            'storage' => $storage,
            'size' => $disk->exists($path) ? (int) $disk->size($path) : null,
        ];
    }

    protected function storeRawAttachment(UploadedFile $file, string $directory): array
    {
        return [
            'file_name' => $this->fileUpload(dir: $directory, format: ImageManager::resolveExtension(file: $file), file: $file),
            'storage' => $this->storageDisk(),
            'size' => $file->getSize(),
        ];
    }

    protected function storeAttachments(array $files, string $directory): array
    {
        $stored = [];

        foreach ($files as $file) {
            if (! $file instanceof UploadedFile) {
                continue;
            }

            $stored[] = $this->isReEncodableImage($file)
                ? $this->storeImageAttachment(file: $file, directory: $directory)
                : $this->storeRawAttachment(file: $file, directory: $directory);
        }

        return $stored;
    }

    public function getAttachmentGroups(Model $model): array
    {
        $groups = ['documents' => [], 'media' => []];
        $storedSizes = $this->storedAttachmentSizes(model: $model);

        foreach ($model->attachment_full_url ?? [] as $attachment) {
            $extension = strtolower(strrchr($attachment['key'], '.'));
            $isDocument = in_array($extension, GlobalConstant::DOCUMENT_EXTENSION, true);

            $groups[$isDocument ? 'documents' : 'media'][] = [
                'name' => $attachment['key'],
                'path' => $attachment['path'],
                'extension' => $extension,
                'isVideo' => in_array($extension, GlobalConstant::VIDEO_EXTENSION, true),
                'size' => $isDocument ? $this->formatStoredSize(bytes: $storedSizes[$attachment['key']] ?? null) : null,
                'link' => $attachment,
            ];
        }

        return $groups;
    }

    private function storedAttachmentSizes(Model $model): array
    {
        $stored = $model->attachment;
        $items = is_string($stored) ? json_decode($stored, true) : $stored;
        $sizes = [];

        foreach (is_array($items) ? $items : [] as $item) {
            $item = (array) $item;
            $fileName = $item['file_name'] ?? $item['image_name'] ?? null;

            if (is_string($fileName) && isset($item['size'])) {
                $sizes[$fileName] = (int) $item['size'];
            }
        }

        return $sizes;
    }

    private function formatStoredSize(?int $bytes): ?string
    {
        return $bytes === null ? null : FileManagerLogic::formatBytes($bytes);
    }

    private function isReEncodableImage(UploadedFile $file): bool
    {
        $extension = '.'.ImageManager::resolveExtension(file: $file);

        return in_array($extension, GlobalConstant::IMAGE_EXTENSION, true);
    }
}

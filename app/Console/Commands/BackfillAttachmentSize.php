<?php

namespace App\Console\Commands;

use App\Enums\GlobalConstant;
use App\Services\New\ChattingService;
use App\Services\New\SupportTicket\SupportTicketConvService;
use App\Services\New\SupportTicket\SupportTicketService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class BackfillAttachmentSize extends Command
{
    protected $signature = 'attachments:backfill-size {--chunk=500 : Rows per batch} {--dry-run : Report what would change without writing}';

    protected $description = 'Record the byte size of document attachments on chat messages and support tickets so rendering never makes a network call';

    public function handle(ChattingService $chattingService, SupportTicketService $supportTicketService, SupportTicketConvService $supportTicketConvService): int
    {
        $chunk = max(1, (int) $this->option('chunk'));
        $isDryRun = (bool) $this->option('dry-run');
        $updatedRows = 0;
        $sizedFiles = 0;

        $sources = [
            [$chattingService, 'chatting'],
            [$supportTicketService, 'support-ticket'],
            [$supportTicketConvService, 'support-ticket'],
        ];

        foreach ($sources as [$service, $directory]) {
            $service->chunkWithAttachment(chunk: $chunk, callback: function ($rows) use ($service, $directory, $isDryRun, &$updatedRows, &$sizedFiles): void {
                foreach ($rows as $row) {
                    $sized = $this->sizeRow(service: $service, row: $row, directory: $directory, isDryRun: $isDryRun);
                    $sizedFiles += $sized;
                    $updatedRows += $sized > 0 ? 1 : 0;
                }
            });
        }

        $this->info(($isDryRun ? 'Would size ' : 'Sized ')."{$sizedFiles} files across {$updatedRows} rows.");

        return self::SUCCESS;
    }

    private function sizeRow(ChattingService|SupportTicketService|SupportTicketConvService $service, Model $row, string $directory, bool $isDryRun): int
    {
        $stored = $row->getRawOriginal('attachment');
        $items = json_decode((string) $stored, true);

        if (! is_array($items)) {
            return 0;
        }

        $sized = 0;

        foreach ($items as $index => $item) {
            $normalized = $this->normalizeItem(item: $item);

            if ($normalized === null || isset($normalized['size']) || ! $this->isDocument(fileName: $normalized['file_name'])) {
                continue;
            }

            $path = $directory.'/'.$normalized['file_name'];
            $disk = Storage::disk($this->diskName(storage: $normalized['storage']));

            if (! $disk->exists($path)) {
                continue;
            }

            $items[$index] = $normalized + ['size' => (int) $disk->size($path)];
            $sized++;
        }

        if ($sized > 0 && ! $isDryRun) {
            $service->updateAttachment(id: (int) $row->getKey(), attachment: json_encode(array_values($items)));
        }

        return $sized;
    }

    private function normalizeItem(mixed $item): ?array
    {
        if (is_string($item)) {
            return ['file_name' => $item, 'storage' => 'public'];
        }

        $item = (array) $item;
        $fileName = $item['file_name'] ?? $item['image_name'] ?? null;

        if (! is_string($fileName) || $fileName === '') {
            return null;
        }

        return ['file_name' => $fileName, 'storage' => $item['storage'] ?? 'public'] + $item;
    }

    private function isDocument(string $fileName): bool
    {
        $extension = strrchr($fileName, '.');

        return $extension !== false && in_array(strtolower($extension), GlobalConstant::DOCUMENT_EXTENSION, true);
    }

    private function diskName(string $storage): string
    {
        return $storage === 's3' && config('filesystems.storage_default') === 's3' ? 's3' : 'public';
    }
}

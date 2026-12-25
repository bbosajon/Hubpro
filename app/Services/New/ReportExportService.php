<?php

namespace App\Services\New;

use App\Jobs\GenerateReportExportJob;
use App\Models\ReportExport;
use App\Services\BaseService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;

class ReportExportService extends BaseService
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [self::STATUS_QUEUED, self::STATUS_PROCESSING, self::STATUS_COMPLETED, self::STATUS_FAILED];

    public const OWNER_ADMIN = 'admin';

    public const OWNER_VENDOR = 'vendor';

    public const REGISTRY_TAG = 'report-export-registries';

    public const PROCESSING_TIMEOUT_SECONDS = 900;

    public const LONGEST_SHARED_QUEUE_JOB_SECONDS = 1800;

    public const WORKER_CADENCE_MINUTES = 5;

    public const QUEUED_WAIT_MINUTES = (self::LONGEST_SHARED_QUEUE_JOB_SECONDS + self::PROCESSING_TIMEOUT_SECONDS) / 60 + self::WORKER_CADENCE_MINUTES;

    public const REASON_TIMED_OUT = 'timed_out';

    public const REASON_UNKNOWN_REPORT = 'unknown_report';

    public const REASON_BUILD_FAILED = 'build_failed';

    public const REASON_STORE_FAILED = 'store_failed';

    public const REASON_LEGACY_UNSUPPORTED = 'legacy_unsupported';

    public const REASONS = [self::REASON_TIMED_OUT, self::REASON_UNKNOWN_REPORT, self::REASON_BUILD_FAILED, self::REASON_STORE_FAILED, self::REASON_LEGACY_UNSUPPORTED];

    private const PRUNE_CHUNK_SIZE = 200;

    private const ORPHAN_GRACE_DAYS = 1;

    public function __construct(ReportExport $reportExport)
    {
        parent::__construct($reportExport);
    }

    public function getList(
        ?string $searchValue = null,
        int|string $dataLimit = DEFAULT_DATA_LIMIT,
        ?int $page = null,
        array $relations = [],
        array $withCount = [],
        array $filters = [],
        ?string $sortBy = null,
        ?string $ownerType = null,
        ?int $ownerId = null,
    ): Collection|LengthAwarePaginator {
        $query = $this->ownerQuery(ownerType: $ownerType, ownerId: $ownerId)
            ->with($relations)
            ->withCount($withCount)
            ->when($searchValue, fn (Builder $builder) => $builder->where('title', 'like', "%{$searchValue}%"))
            ->latest('id');

        $this->applyFilters($query, $filters);

        return $dataLimit === 'all'
            ? $query->get()
            : $query->paginate(perPage: (int) $dataLimit, page: $page)
                ->appends($this->listQueryString($searchValue, $sortBy, $filters));
    }

    public function find(mixed $id, array $relations = [], ?string $ownerType = null, ?int $ownerId = null): ?Model
    {
        return $this->ownerQuery(ownerType: $ownerType, ownerId: $ownerId)->with($relations)->find($id);
    }

    public function create(array $data): Model
    {
        return $this->query()->create([
            'owner_type' => $data['owner_type'],
            'owner_id' => $data['owner_id'],
            'business_module' => $data['business_module'],
            'report' => $data['report'],
            'title' => $data['title'],
            'file_name' => $data['file_name'],
            'disk' => $this->exportDisk(),
            'path' => $this->storagePath(fileName: $data['file_name']),
            'status' => self::STATUS_QUEUED,
            'parameters' => $data['parameters'] ?? [],
            'parameters_hash' => $data['parameters_hash'],
            'locale' => $data['locale'] ?? null,
        ]);
    }

    public function findActiveDuplicate(string $ownerType, int $ownerId, string $report, string $parametersHash): ?Model
    {
        return $this->query()
            ->where('owner_type', $ownerType)
            ->where('owner_id', $ownerId)
            ->where('report', $report)
            ->where('parameters_hash', $parametersHash)
            ->whereIn('status', [self::STATUS_QUEUED, self::STATUS_PROCESSING])
            ->latest('id')
            ->first();
    }

    public function markProcessing(mixed $id): bool
    {
        return (bool) $this->query()
            ->where('id', $id)
            ->where('status', self::STATUS_QUEUED)
            ->update(['status' => self::STATUS_PROCESSING]);
    }

    public function markCompleted(mixed $id, int $rowCount): bool
    {
        $export = $this->query()->where('status', self::STATUS_PROCESSING)->find($id);

        if ($export === null) {
            return false;
        }

        $storage = Storage::disk($export->disk);

        return (bool) $this->query()->where('id', $export->id)->where('status', self::STATUS_PROCESSING)->update([
            'status' => self::STATUS_COMPLETED,
            'row_count' => $rowCount,
            'file_size' => $storage->exists($export->path) ? $storage->size($export->path) : 0,
            'failure_reason' => null,
            'completed_at' => now(),
        ]);
    }

    public function markFailed(mixed $id, string $reason): bool
    {
        $export = $this->query()->where('status', '!=', self::STATUS_COMPLETED)->find($id);

        if ($export === null) {
            return false;
        }

        $this->deleteExportFile(disk: $export->disk, path: $export->path);

        return (bool) $this->query()->where('id', $export->id)->update([
            'status' => self::STATUS_FAILED,
            'failure_reason' => Str::limit($reason, 1000),
        ]);
    }

    public function isStaleQueued(Model $export): bool
    {
        return $export->status === self::STATUS_QUEUED
            && $export->created_at->lt(now()->subMinutes((int) config('exports.stale_queued_minutes')));
    }

    public function isStaleProcessing(Model $export): bool
    {
        return $export->status === self::STATUS_PROCESSING
            && $export->updated_at->lt(now()->subSeconds($this->processingWindowSeconds()));
    }

    public function isRetryable(Model $export): bool
    {
        if ($export->failure_reason === self::REASON_LEGACY_UNSUPPORTED) {
            return false;
        }

        return $export->status === self::STATUS_FAILED
            || $this->isStaleQueued(export: $export)
            || $this->isStaleProcessing(export: $export);
    }

    public function retry(int $id, string $ownerType, int $ownerId): bool
    {
        $export = $this->ownerQuery(ownerType: $ownerType, ownerId: $ownerId)->find($id);

        if ($export === null || ! $this->isRetryable(export: $export)) {
            return false;
        }

        $isReset = (bool) $this->query()
            ->where('id', $export->id)
            ->where('status', $export->status)
            ->update([
                'status' => self::STATUS_QUEUED,
                'row_count' => 0,
                'file_size' => 0,
                'failure_reason' => null,
                'completed_at' => null,
                'created_at' => now(),
            ]);

        if ($isReset) {
            GenerateReportExportJob::dispatch(exportId: $export->id);
        }

        return $isReset;
    }

    public function delete(mixed $id): bool
    {
        $export = $this->query()->find($id);

        if ($export === null || ! $this->deleteExportFile(disk: $export->disk, path: $export->path)) {
            return false;
        }

        return (bool) $export->delete();
    }

    /** @return array{timed_out: int, deleted: int, orphans: int} */
    public function pruneExpired(): array
    {
        return [
            'timed_out' => $this->failStaleExports(),
            'deleted' => $this->deleteExpiredExports(),
            'orphans' => $this->deleteOrphanFiles(),
        ];
    }

    public function buildFileName(string $report, string $extension): string
    {
        return Str::slug($report).'-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(6)).'.'.$extension;
    }

    public function downloadFileName(string $report, array $parameters, string $extension): string
    {
        $baseName = $this->definedBaseName(definition: $this->reportDefinition(report: $report), parameters: $parameters);

        return $baseName === null
            ? $this->buildFileName(report: $report, extension: $extension)
            : $baseName.'.'.$extension;
    }

    public function downloadName(ReportExport $export): string
    {
        $baseName = $this->definedBaseName(definition: $this->reportDefinition(report: $export->report), parameters: $export->parameters ?? []);
        $extension = pathinfo((string) $export->file_name, PATHINFO_EXTENSION);

        return $baseName === null || $extension === ''
            ? (string) $export->file_name
            : $baseName.'.'.$extension;
    }

    public function businessModuleFor(string $report, array $parameters): string
    {
        $module = $this->reportDefinition(report: $report)['module'] ?? null;

        return (string) (is_callable($module) ? $module($parameters) : $module);
    }

    public function storagePath(string $fileName): string
    {
        return config('exports.directory').'/'.$fileName;
    }

    public function parametersHash(array $parameters, string $extension, ?string $locale = null): string
    {
        return hash('sha256', json_encode([$this->sortedParameters(parameters: $parameters), $extension, $locale]));
    }

    /** @return array{title: string, module: string|callable, count: callable, build: callable, threshold?: int, file_name?: string|callable}|null */
    public function reportDefinition(string $report): ?array
    {
        return $this->registeredReports()[$report] ?? null;
    }

    /** @return array<string, array{title: string, module: string|callable, count: callable, build: callable, threshold?: int, file_name?: string|callable}> */
    public function registeredReports(): array
    {
        $definitions = [];

        foreach (app()->tagged(self::REGISTRY_TAG) as $registry) {
            foreach ($registry->reports() as $report => $definition) {
                if (array_key_exists($report, $definitions)) {
                    throw new LogicException('Report export key ['.$report.'] is registered more than once');
                }

                $definitions[$report] = $definition;
            }
        }

        return $definitions;
    }

    private function definedBaseName(?array $definition, array $parameters): ?string
    {
        $fileName = $definition['file_name'] ?? null;

        if ($fileName === null) {
            return null;
        }

        $baseName = is_string($fileName) ? $fileName : $fileName($parameters);
        $sanitizedBaseName = trim((string) preg_replace('/[\\\\\/:*?"<>|\p{Cc}]+/u', '', (string) $baseName), ' .');

        return $sanitizedBaseName === '' ? null : $sanitizedBaseName;
    }

    private function ownerQuery(?string $ownerType, ?int $ownerId): Builder
    {
        return $this->query()
            ->when($ownerType !== null, fn (Builder $builder) => $builder->where('owner_type', $ownerType))
            ->when($ownerId !== null, fn (Builder $builder) => $builder->where('owner_id', $ownerId));
    }

    private function failStaleExports(): int
    {
        $staleQueued = $this->query()
            ->where('status', self::STATUS_QUEUED)
            ->where('created_at', '<', now()->subMinutes((int) config('exports.stale_queued_minutes')));

        $staleProcessing = $this->query()
            ->where('status', self::STATUS_PROCESSING)
            ->where('updated_at', '<', now()->subSeconds($this->processingWindowSeconds()));

        $timedOut = 0;

        foreach ([$staleQueued, $staleProcessing] as $staleQuery) {
            $staleQuery->chunkById(self::PRUNE_CHUNK_SIZE, function (Collection $exports) use (&$timedOut): void {
                foreach ($exports as $export) {
                    $timedOut += (int) $this->markFailed(id: $export->id, reason: self::REASON_TIMED_OUT);
                }
            });
        }

        return $timedOut;
    }

    private function deleteExpiredExports(): int
    {
        $cutoff = $this->retentionCutoff();
        $deleted = 0;

        $this->query()
            ->where(fn (Builder $builder) => $builder
                ->where(fn (Builder $completed) => $completed
                    ->where('status', self::STATUS_COMPLETED)
                    ->where('completed_at', '<', $cutoff))
                ->orWhere(fn (Builder $failed) => $failed
                    ->where('status', self::STATUS_FAILED)
                    ->where('updated_at', '<', $cutoff)))
            ->chunkById(self::PRUNE_CHUNK_SIZE, function (Collection $exports) use (&$deleted): void {
                foreach ($exports as $export) {
                    if ($this->deleteExportFile(disk: $export->disk, path: $export->path)) {
                        $deleted += (int) $export->delete();
                    }
                }
            });

        return $deleted;
    }

    private function deleteOrphanFiles(): int
    {
        $storage = Storage::disk($this->exportDisk());
        $orphanCutoff = now()->subDays((int) config('exports.retention_days') + self::ORPHAN_GRACE_DAYS)->getTimestamp();
        $deleted = 0;

        foreach (array_chunk($storage->files(config('exports.directory')), self::PRUNE_CHUNK_SIZE) as $paths) {
            $trackedPaths = $this->query()->whereIn('path', $paths)->pluck('path')->all();

            foreach (array_diff($paths, $trackedPaths) as $path) {
                if ($storage->lastModified($path) < $orphanCutoff && $storage->delete($path)) {
                    $deleted++;
                }
            }
        }

        return $deleted;
    }

    private function deleteExportFile(?string $disk, ?string $path): bool
    {
        if ($path === null || $path === '') {
            return true;
        }

        $storage = Storage::disk($disk ?: $this->exportDisk());

        return ! $storage->exists($path) || $storage->delete($path);
    }

    private function sortedParameters(array $parameters): array
    {
        ksort($parameters);

        return array_map(
            fn ($value) => is_array($value) ? $this->sortedParameters(parameters: $value) : $value,
            $parameters,
        );
    }

    private function retentionCutoff(): Carbon
    {
        return now()->subDays((int) config('exports.retention_days'));
    }

    private function processingWindowSeconds(): int
    {
        return self::PROCESSING_TIMEOUT_SECONDS + (int) config('queue.connections.database_exports.retry_after');
    }

    private function exportDisk(): string
    {
        return (string) config('exports.disk');
    }
}

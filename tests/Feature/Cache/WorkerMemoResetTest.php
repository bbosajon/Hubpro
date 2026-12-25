<?php

namespace Tests\Feature\Cache;

use App\Enums\CacheGroup;
use App\Models\BusinessSetting;
use App\Services\Cache\AppCache;
use App\Services\New\BusinessSettingService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class WorkerMemoResetTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const QUEUE_NAME = 'ca-t06-worker-memo-reset';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        forgetWebConfig();
        WebConfigSnapshotJob::$observations = [];
    }

    public function test_a_worker_job_reads_settings_written_after_the_previous_job(): void
    {
        $this->storeSetting(type: 'company_name', value: 'Worker memo before');
        $this->storeSetting(type: 'pagination_limit', value: '17');

        Queue::connection('database')->pushOn(self::QUEUE_NAME, new WebConfigSnapshotJob(
            nextCompanyName: 'Worker memo after',
            nextPaginationLimit: '29',
        ));
        Queue::connection('database')->pushOn(self::QUEUE_NAME, new WebConfigSnapshotJob);

        $this->app['queue.worker']->daemon('database', self::QUEUE_NAME, new WorkerOptions(
            memory: 1024,
            sleep: 0,
            force: true,
            stopWhenEmpty: true,
            maxJobs: 2,
        ));

        $this->assertSame([
            ['company_name' => 'Worker memo before', 'pagination_limit' => '17'],
            ['company_name' => 'Worker memo after', 'pagination_limit' => '29'],
        ], WebConfigSnapshotJob::$observations);
    }

    public function test_a_queue_job_flushes_the_request_memo_before_it_runs(): void
    {
        RequestMemo::remember(key: 'ca-t06-probe', resolver: fn (): string => 'stale');

        Queue::connection('sync')->push(new WebConfigSnapshotJob);

        $this->assertSame('fresh', RequestMemo::remember(key: 'ca-t06-probe', resolver: fn (): string => 'fresh'));
    }

    public function test_a_setting_update_is_visible_to_the_next_read_in_the_same_request(): void
    {
        $this->storeSetting(type: 'company_name', value: 'Request memo before');
        $this->storeSetting(type: 'pagination_limit', value: '13');

        $this->assertSame('Request memo before', getWebConfig(name: 'company_name'));
        $this->assertSame('13', Helpers::pagination_limit());

        $businessSettingService = $this->app->make(BusinessSettingService::class);
        $businessSettingService->updateBy(params: ['type' => 'company_name'], data: ['value' => 'Request memo after']);
        $businessSettingService->updateBy(params: ['type' => 'pagination_limit'], data: ['value' => '31']);

        $this->assertSame('Request memo after', getWebConfig(name: 'company_name'));
        $this->assertSame('31', Helpers::pagination_limit());
    }

    private function storeSetting(string $type, string $value): void
    {
        BusinessSetting::query()->updateOrCreate(['type' => $type], ['value' => $value]);
        forgetWebConfig();
    }
}

class WebConfigSnapshotJob implements ShouldQueue
{
    use Queueable;

    public static array $observations = [];

    public function __construct(
        public ?string $nextCompanyName = null,
        public ?string $nextPaginationLimit = null,
    ) {}

    public function handle(): void
    {
        self::$observations[] = [
            'company_name' => getWebConfig(name: 'company_name'),
            'pagination_limit' => (string) Helpers::pagination_limit(),
        ];

        if ($this->nextCompanyName !== null) {
            BusinessSetting::query()->where('type', 'company_name')->update(['value' => $this->nextCompanyName]);
            BusinessSetting::query()->where('type', 'pagination_limit')->update(['value' => $this->nextPaginationLimit]);
            AppCache::forgetGroup(CacheGroup::SETTINGS);
        }
    }
}

<?php

namespace Tests\Feature\Erp;

use App\Jobs\DispatchErpWebhookJob;
use App\Models\Seller;
use App\Services\New\ErpApiTokenService;
use App\Services\New\ErpWebhookDeliveryService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;
use Throwable;

class ErpWebhookDispatchTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const SUBSCRIBER_HOSTS = ['alpha.erp.test', 'bravo.erp.test', 'charlie.erp.test'];

    private const FAILING_HOST = 'bravo.erp.test';

    private array $tokenIdsByHost = [];

    protected function setUp(): void
    {
        parent::setUp();

        $tokenService = app(ErpApiTokenService::class);

        foreach ($tokenService->getList(dataLimit: 'all') as $existing) {
            $tokenService->updateStatus(id: $existing->id, status: false);
        }

        foreach (self::SUBSCRIBER_HOSTS as $host) {
            $token = $tokenService->create(data: [
                'name' => $host,
                'api_key' => Str::random(40),
                'api_secret' => Str::random(40),
                'webhook_url' => 'https://'.$host.'/hook',
            ]);

            $this->tokenIdsByHost[$host] = (int) $token->id;
        }
    }

    public function test_seller_update_pushes_one_job_per_token_with_a_shared_idempotency_key(): void
    {
        Queue::fake();

        $this->touchSeller();

        $jobs = Queue::pushed(DispatchErpWebhookJob::class)->filter(fn (DispatchErpWebhookJob $job): bool => $job->event === 'vendor.updated');

        $this->assertCount(3, $jobs);
        $this->assertEqualsCanonicalizing(array_values($this->tokenIdsByHost), $jobs->pluck('tokenId')->all());
        $this->assertCount(1, $jobs->pluck('idempotencyKey')->unique());
    }

    public function test_only_the_failing_subscriber_job_fails_and_every_outcome_is_logged(): void
    {
        Queue::fake();

        $this->touchSeller();

        $jobs = Queue::pushed(DispatchErpWebhookJob::class)->filter(fn (DispatchErpWebhookJob $job): bool => $job->event === 'vendor.updated');

        Http::fake([
            self::FAILING_HOST.'/*' => Http::response('boom', 500),
            '*' => Http::response('ok', 200),
        ]);

        $failedJobs = [];

        foreach ($jobs as $job) {
            try {
                $job->handle(app(ErpApiTokenService::class), app(ErpWebhookDeliveryService::class));
            } catch (Throwable $exception) {
                $job->failed($exception);
                $failedJobs[] = $job;
            }
        }

        $this->assertCount(1, $failedJobs);
        $this->assertSame($this->tokenIdsByHost[self::FAILING_HOST], $failedJobs[0]->tokenId);

        $deliveryService = app(ErpWebhookDeliveryService::class);

        foreach ($this->tokenIdsByHost as $host => $tokenId) {
            $row = $deliveryService->findBy(params: ['erp_api_token_id' => $tokenId]);

            $this->assertNotNull($row);
            $this->assertSame(
                $host === self::FAILING_HOST ? ErpWebhookDeliveryService::STATUS_FAILED : ErpWebhookDeliveryService::STATUS_DELIVERED,
                $row->status,
            );
        }

        $this->assertSame(1, $deliveryService->getList(dataLimit: 'all', filters: ['status' => ErpWebhookDeliveryService::STATUS_FAILED, 'erp_api_token_id' => array_values($this->tokenIdsByHost)])->count());
        $this->assertSame(2, $deliveryService->getList(dataLimit: 'all', filters: ['status' => ErpWebhookDeliveryService::STATUS_DELIVERED, 'erp_api_token_id' => array_values($this->tokenIdsByHost)])->count());

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Idempotency-Key', $jobs->first()->idempotencyKey));
    }

    public function test_an_already_delivered_job_is_not_sent_again(): void
    {
        Queue::fake();

        $this->touchSeller();

        $job = Queue::pushed(DispatchErpWebhookJob::class)->first(fn (DispatchErpWebhookJob $job): bool => $job->event === 'vendor.updated');

        Http::fake(['*' => Http::response('ok', 200)]);

        $job->handle(app(ErpApiTokenService::class), app(ErpWebhookDeliveryService::class));
        $job->handle(app(ErpApiTokenService::class), app(ErpWebhookDeliveryService::class));

        Http::assertSentCount(1);
    }

    public function test_a_delivery_another_worker_is_already_sending_is_released_instead_of_posted_twice(): void
    {
        Queue::fake();

        $this->touchSeller();

        $job = Queue::pushed(DispatchErpWebhookJob::class)->first(fn (DispatchErpWebhookJob $job): bool => $job->event === 'vendor.updated');

        Http::fake(['*' => Http::response('ok', 200)]);

        $otherWorkerLock = Cache::lock('6v:erp-webhook-delivery:'.$job->tokenId.':'.$job->idempotencyKey, 180);
        $this->assertTrue($otherWorkerLock->get());

        try {
            $job->withFakeQueueInteractions();
            $job->handle(app(ErpApiTokenService::class), app(ErpWebhookDeliveryService::class));
        } finally {
            $otherWorkerLock->release();
        }

        Http::assertNothingSent();
        $job->assertReleased(delay: 30);
        $this->assertNull(app(ErpWebhookDeliveryService::class)->findBy(params: ['erp_api_token_id' => $job->tokenId, 'idempotency_key' => $job->idempotencyKey]));
    }

    public function test_job_uses_attempt_limit_and_backoff_instead_of_a_deadline(): void
    {
        $job = new DispatchErpWebhookJob(tokenId: 1, event: 'vendor.updated', payload: [], modelType: 'vendor', modelId: 1, idempotencyKey: 'key');

        $this->assertSame(5, $job->tries);
        $this->assertSame(120, $job->timeout);
        $this->assertSame([60, 300, 900, 3600], $job->backoff());
        $this->assertFalse(method_exists($job, 'retryUntil'));
    }

    public function test_returning_to_an_earlier_state_gets_a_new_idempotency_key_but_a_replay_keeps_its_key(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response('ok', 200)]);

        $seller = Seller::query()->where('status', 'approved')->orderBy('id')->firstOrFail();
        $baseTime = Carbon::now()->startOfSecond();

        foreach (['suspended', 'approved'] as $step => $status) {
            Carbon::setTestNow($baseTime->copy()->addSeconds(($step + 1) * 10));
            $seller->forceFill(['status' => $status])->save();
        }

        Carbon::setTestNow();

        $jobs = Queue::pushed(DispatchErpWebhookJob::class)->filter(fn (DispatchErpWebhookJob $job): bool => $job->event === 'vendor.updated' && $job->modelId === (int) $seller->id);
        $keys = $jobs->pluck('idempotencyKey')->unique()->values();

        $this->assertCount(2, $keys);

        $tokenId = $this->tokenIdsByHost['alpha.erp.test'];
        $forToken = $jobs->filter(fn (DispatchErpWebhookJob $job): bool => $job->tokenId === $tokenId)->values();

        foreach ($forToken as $job) {
            $job->handle(app(ErpApiTokenService::class), app(ErpWebhookDeliveryService::class));
        }

        $alphaRequests = collect(Http::recorded())->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'alpha.erp.test'));

        $this->assertSame($forToken->count(), $alphaRequests->count());

        $forToken->first()->handle(app(ErpApiTokenService::class), app(ErpWebhookDeliveryService::class));

        $this->assertSame($forToken->count(), collect(Http::recorded())->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'alpha.erp.test'))->count());
    }

    public function test_two_different_states_saved_in_the_same_second_get_different_idempotency_keys(): void
    {
        Queue::fake();

        $seller = Seller::query()->where('status', 'approved')->orderBy('id')->firstOrFail();
        Carbon::setTestNow(Carbon::now()->startOfSecond()->addSeconds(30));

        $seller->forceFill(['status' => 'suspended'])->save();
        $seller->forceFill(['status' => 'approved'])->save();

        Carbon::setTestNow();

        $keys = Queue::pushed(DispatchErpWebhookJob::class)
            ->filter(fn (DispatchErpWebhookJob $job): bool => $job->event === 'vendor.updated' && $job->modelId === (int) $seller->id)
            ->pluck('idempotencyKey')
            ->unique()
            ->values();

        $this->assertCount(2, $keys);
    }

    public function test_a_pre_deploy_queued_payload_fans_out_into_per_token_jobs(): void
    {
        $serialized = sprintf(
            'O:%d:"%s":2:{s:8:"%sevent";s:14:"vendor.updated";s:10:"%spayload";a:2:{s:2:"id";i:77;s:4:"name";s:13:"Legacy vendor";}}',
            strlen(DispatchErpWebhookJob::class),
            DispatchErpWebhookJob::class,
            "\0*\0",
            "\0*\0",
        );

        $job = unserialize($serialized);

        $this->assertInstanceOf(DispatchErpWebhookJob::class, $job);

        Queue::fake();

        $job->handle(app(ErpApiTokenService::class), app(ErpWebhookDeliveryService::class));

        $fanned = Queue::pushed(DispatchErpWebhookJob::class);

        $this->assertCount(3, $fanned);
        $this->assertEqualsCanonicalizing(array_values($this->tokenIdsByHost), $fanned->pluck('tokenId')->all());
        $this->assertSame('vendor.updated', $fanned->first()->event);
        $this->assertSame(77, $fanned->first()->modelId);

        $job->failed(new \RuntimeException('boom'));
    }

    private function touchSeller(): void
    {
        $seller = Seller::query()->where('status', 'approved')->orderBy('id')->firstOrFail();

        $seller->forceFill(['f_name' => 'Webhook'.Str::random(6)])->save();
    }
}

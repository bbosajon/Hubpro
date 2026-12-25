<?php

namespace Tests\Feature\Auction;

use App\Utils\RequestMemo;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\Auction\app\Enums\AuctionNotificationKey;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Events\AuctionNewBidPlacedEvent;
use Modules\Auction\app\Events\AuctionWentLiveEvent;
use Modules\Auction\app\Jobs\SendAuctionNotificationChunkJob;
use Modules\Auction\app\Listeners\AuctionNewBidPlacedListener;
use Modules\Auction\app\Listeners\AuctionWentLiveListener;
use Modules\Auction\app\Models\AuctionProduct;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class AuctionNotificationFanOutTest extends ContractTestCase
{
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const PUSH_CLIENT_EMAIL = 'fan-out-test@example.com';

    private static int $customerBatch = 0;

    #[Test]
    public function a_bid_outbidding_450_earlier_bidders_queues_three_chunk_jobs(): void
    {
        Queue::fake();

        $auction = $this->seedAuction();
        $bidderId = $this->seedCustomers(count: 1)[0];
        $participantIds = $this->seedCustomers(count: 450);
        $this->seedParticipants(auctionId: $auction->id, userIds: [$bidderId, ...$participantIds]);
        $this->placeBids(auctionId: $auction->id, userIds: $participantIds);
        $bidId = $this->placeBid(auctionId: $auction->id, userId: $bidderId);

        app(AuctionNewBidPlacedListener::class)->handle(new AuctionNewBidPlacedEvent(
            auctionProduct: AuctionProduct::query()->find($auction->id),
            bidderId: $bidderId,
            previousHighBidderId: null,
            bidId: $bidId,
        ));

        Queue::assertPushedOn(SendAuctionNotificationChunkJob::BID_QUEUE, SendAuctionNotificationChunkJob::class);
        Queue::assertNotPushed(SendAuctionNotificationChunkJob::class, fn (SendAuctionNotificationChunkJob $job): bool => $job->queue === SendAuctionNotificationChunkJob::QUEUE);
        Queue::assertPushed(SendAuctionNotificationChunkJob::class, 3);
        Queue::assertPushed(
            SendAuctionNotificationChunkJob::class,
            fn (SendAuctionNotificationChunkJob $job): bool => $job->type === AuctionNotificationKey::OUTBID
                && count($job->receiverIds) <= SendAuctionNotificationChunkJob::RECIPIENTS_PER_CHUNK
                && ! in_array($bidderId, $job->receiverIds, true),
        );

        $queuedReceiverIds = Queue::pushed(SendAuctionNotificationChunkJob::class)
            ->flatMap(fn (SendAuctionNotificationChunkJob $job): array => $job->receiverIds)
            ->sort()->values()->all();
        $this->assertSame(collect($participantIds)->sort()->values()->all(), $queuedReceiverIds);
    }

    #[Test]
    public function only_bidders_beaten_by_the_new_bid_are_told_they_were_outbid(): void
    {
        Queue::fake();

        $auction = $this->seedAuction();
        [$bidderId, $earlierBidderId, $withdrawnBidderId, $watcherId, $laterBidderId] = $this->seedCustomers(count: 5);
        $this->seedParticipants(auctionId: $auction->id, userIds: [$bidderId, $earlierBidderId, $withdrawnBidderId, $watcherId, $laterBidderId]);
        $this->placeBid(auctionId: $auction->id, userId: $earlierBidderId);
        $this->placeBid(auctionId: $auction->id, userId: $earlierBidderId);
        DB::table('auction_bids')->where('id', $this->placeBid(auctionId: $auction->id, userId: $withdrawnBidderId))->update(['is_withdraw_bid' => 1]);
        $bidId = $this->placeBid(auctionId: $auction->id, userId: $bidderId);
        $this->placeBid(auctionId: $auction->id, userId: $laterBidderId);

        app(AuctionNewBidPlacedListener::class)->handle(new AuctionNewBidPlacedEvent(
            auctionProduct: AuctionProduct::query()->find($auction->id),
            bidderId: $bidderId,
            previousHighBidderId: $earlierBidderId,
            bidId: $bidId,
        ));

        $outbidReceiverIds = Queue::pushed(SendAuctionNotificationChunkJob::class)
            ->filter(fn (SendAuctionNotificationChunkJob $job): bool => $job->type === AuctionNotificationKey::OUTBID)
            ->flatMap(fn (SendAuctionNotificationChunkJob $job): array => $job->receiverIds)
            ->values()
            ->all();

        $this->assertSame([$earlierBidderId], $outbidReceiverIds);
    }

    #[Test]
    public function a_went_live_auction_queues_one_chunk_job_per_two_hundred_participants(): void
    {
        Queue::fake();

        $auction = $this->seedAuction(['went_live_notified_at' => now()]);
        $this->seedParticipants(auctionId: $auction->id, userIds: $this->seedCustomers(count: 201));

        app(AuctionWentLiveListener::class)->handle(new AuctionWentLiveEvent(AuctionProduct::query()->find($auction->id)));

        Queue::assertPushed(SendAuctionNotificationChunkJob::class, 2);
        Queue::assertPushed(
            SendAuctionNotificationChunkJob::class,
            fn (SendAuctionNotificationChunkJob $job): bool => $job->type === AuctionNotificationKey::WENT_LIVE && $job->senderId === null,
        );
    }

    #[Test]
    public function running_a_chunk_job_twice_stores_no_duplicate_rows_and_sends_no_second_push(): void
    {
        $this->givenPushCredentials();
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'projects/fan-out/messages/1'])]);

        $auction = $this->seedAuction();
        $receiverIds = $this->seedCustomers(count: 3, withPushToken: true);

        $job = new SendAuctionNotificationChunkJob(
            auctionProductId: $auction->id,
            auctionProductSlug: $auction->slug,
            type: AuctionNotificationKey::OUTBID,
            receiverIds: $receiverIds,
            senderId: null,
            senderType: OwnerType::CUSTOMER,
            sourceEventId: '987654',
        );

        app()->call([$job, 'handle']);
        $pushesAfterFirstRun = Http::recorded()->count();
        app()->call([$job, 'handle']);

        $this->assertSame(3, $pushesAfterFirstRun);
        $this->assertSame($pushesAfterFirstRun, Http::recorded()->count());
        $this->assertSame(3, DB::table('auction_notifications')
            ->where('auction_product_id', $auction->id)
            ->where('type', AuctionNotificationKey::OUTBID)
            ->count());
        $this->assertSame(
            "{$auction->id}:{$receiverIds[0]}:".AuctionNotificationKey::OUTBID.':987654',
            DB::table('auction_notifications')->where('auction_product_id', $auction->id)->where('receiver_id', $receiverIds[0])->value('dedupe_key'),
        );
    }

    #[Test]
    public function a_duplicate_chunk_job_running_in_parallel_pushes_each_recipient_once(): void
    {
        $this->givenPushCredentials();
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'projects/fan-out/messages/1'])]);

        $auction = $this->seedAuction();
        $receiverIds = $this->seedCustomers(count: 3, withPushToken: true);
        $firstJob = $this->outbidChunkJob(auctionId: $auction->id, slug: $auction->slug, receiverIds: $receiverIds, sourceEventId: '555001');
        $parallelJob = $this->outbidChunkJob(auctionId: $auction->id, slug: $auction->slug, receiverIds: $receiverIds, sourceEventId: '555001');

        $parallelJobHasRun = false;
        DB::connection()->beforeExecuting(function (string $query) use (&$parallelJobHasRun, $parallelJob): void {
            if ($parallelJobHasRun || ! str_starts_with(strtolower($query), 'insert ignore into `auction_notifications`')) {
                return;
            }

            $parallelJobHasRun = true;
            app()->call([$parallelJob, 'handle']);
        });

        app()->call([$firstJob, 'handle']);

        $this->assertTrue($parallelJobHasRun);
        $this->assertSame(3, $this->fcmPushCount());
        $this->assertSame(3, DB::table('auction_notifications')->where('auction_product_id', $auction->id)->count());
    }

    #[Test]
    public function the_same_chunk_dispatched_twice_is_queued_once(): void
    {
        Queue::fake();

        $auction = $this->seedAuction();
        $receiverIds = $this->seedCustomers(count: 2);

        foreach ([1, 2] as $attempt) {
            SendAuctionNotificationChunkJob::dispatch(
                auctionProductId: $auction->id,
                auctionProductSlug: $auction->slug,
                type: AuctionNotificationKey::OUTBID,
                receiverIds: $receiverIds,
                senderId: null,
                senderType: OwnerType::CUSTOMER,
                sourceEventId: '555002',
            );
        }

        Queue::assertPushed(SendAuctionNotificationChunkJob::class, 1);
    }

    #[Test]
    public function a_failed_access_token_fetch_stores_nothing_so_the_retry_still_pushes(): void
    {
        $this->givenPushCredentials(cacheAccessToken: false);
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response([], 500),
            'fcm.googleapis.com/*' => Http::response(['name' => 'projects/fan-out/messages/1']),
        ]);

        $auction = $this->seedAuction();
        $receiverIds = $this->seedCustomers(count: 3, withPushToken: true);
        $job = $this->outbidChunkJob(auctionId: $auction->id, slug: $auction->slug, receiverIds: $receiverIds, sourceEventId: '555003');

        $failure = null;
        try {
            app()->call([$job, 'handle']);
        } catch (\RuntimeException $exception) {
            $failure = $exception;
        }

        $this->assertNotNull($failure);
        $this->assertSame(0, DB::table('auction_notifications')->where('auction_product_id', $auction->id)->count());
        $this->assertSame(0, $this->fcmPushCount());

        Cache::put('fcm_access_token_'.md5(self::PUSH_CLIENT_EMAIL), 'fan-out-access-token', 600);
        app()->call([$job, 'handle']);

        $this->assertSame(3, DB::table('auction_notifications')->where('auction_product_id', $auction->id)->count());
        $this->assertSame(3, $this->fcmPushCount());
    }

    #[Test]
    public function each_bid_and_each_went_live_carry_their_own_source_event_id(): void
    {
        Queue::fake();

        $auction = $this->seedAuction(['went_live_notified_at' => now()]);
        [$bidderId, $earlierBidderId] = $this->seedCustomers(count: 2);
        $this->seedParticipants(auctionId: $auction->id, userIds: [$bidderId, $earlierBidderId]);
        $this->placeBid(auctionId: $auction->id, userId: $earlierBidderId);
        $bidIds = [$this->placeBid(auctionId: $auction->id, userId: $bidderId), $this->placeBid(auctionId: $auction->id, userId: $bidderId)];
        $product = AuctionProduct::query()->find($auction->id);

        foreach ($bidIds as $bidId) {
            app(AuctionNewBidPlacedListener::class)->handle(new AuctionNewBidPlacedEvent(
                auctionProduct: $product,
                bidderId: $bidderId,
                previousHighBidderId: null,
                bidId: $bidId,
            ));
        }

        foreach ([1700000000, 1700009999] as $wentLiveTimestamp) {
            app(AuctionWentLiveListener::class)->handle(new AuctionWentLiveEvent(auctionProduct: $product, wentLiveTimestamp: $wentLiveTimestamp));
        }

        $this->assertEqualsCanonicalizing(
            [(string) $bidIds[0], (string) $bidIds[1], '1700000000', '1700009999'],
            Queue::pushed(SendAuctionNotificationChunkJob::class)->pluck('sourceEventId')->all(),
        );
    }

    #[Test]
    public function a_bid_event_queued_before_the_bid_id_existed_still_resolves_a_source_event_id(): void
    {
        $event = unserialize(serialize(new AuctionNewBidPlacedEvent(
            auctionProduct: AuctionProduct::query()->find($this->seedAuction()->id),
            bidderId: 1,
            previousHighBidderId: null,
        )));

        $this->assertNull($event->bidId);
        $this->assertNull((new \ReflectionClass(AuctionWentLiveEvent::class))->newInstanceWithoutConstructor()->wentLiveTimestamp);
    }

    #[Test]
    public function the_went_live_command_dispatches_once_per_auction(): void
    {
        Queue::fake();
        Event::fake([AuctionWentLiveEvent::class]);

        $auction = $this->seedAuction(['went_live_notified_at' => null]);

        Artisan::call('auction:process-expired-claims');
        Artisan::call('auction:process-expired-claims');

        $this->assertSame(1, collect(Event::dispatched(AuctionWentLiveEvent::class))
            ->filter(fn (array $arguments): bool => $arguments[0]->auctionProduct->id === $auction->id)
            ->count());
    }

    private function givenPushCredentials(bool $cacheAccessToken = true): void
    {
        RequestMemo::forget(key: 'web-config:value:push_notification_key');
        RequestMemo::remember(key: 'web-config:value:push_notification_key', resolver: fn () => [
            'project_id' => 'fan-out',
            'client_email' => self::PUSH_CLIENT_EMAIL,
            'private_key' => $cacheAccessToken ? 'unused-because-the-access-token-is-cached' : $this->throwawayPrivateKey(),
        ]);

        Cache::forget('fcm_access_token_'.md5(self::PUSH_CLIENT_EMAIL));

        if ($cacheAccessToken) {
            Cache::put('fcm_access_token_'.md5(self::PUSH_CLIENT_EMAIL), 'fan-out-access-token', 600);
        }
    }

    private function throwawayPrivateKey(): string
    {
        openssl_pkey_export(openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]), $privateKey);

        return $privateKey;
    }

    private function fcmPushCount(): int
    {
        return Http::recorded()->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'fcm.googleapis.com'))->count();
    }

    private function outbidChunkJob(int $auctionId, string $slug, array $receiverIds, string $sourceEventId): SendAuctionNotificationChunkJob
    {
        return new SendAuctionNotificationChunkJob(
            auctionProductId: $auctionId,
            auctionProductSlug: $slug,
            type: AuctionNotificationKey::OUTBID,
            receiverIds: $receiverIds,
            senderId: null,
            senderType: OwnerType::CUSTOMER,
            sourceEventId: $sourceEventId,
        );
    }

    private function seedCustomers(int $count, bool $withPushToken = false): array
    {
        $batch = ++self::$customerBatch;
        $emailPrefix = "fan-out-{$batch}-".uniqid().'-';
        $rows = [];

        for ($index = 1; $index <= $count; $index++) {
            $rows[] = [
                'f_name' => 'Fan out',
                'l_name' => "Customer {$batch}-{$index}",
                'phone' => "+8809{$batch}".str_pad((string) $index, 6, '0', STR_PAD_LEFT),
                'email' => $emailPrefix.str_pad((string) $index, 4, '0', STR_PAD_LEFT).'@example.com',
                'password' => 'not-a-real-hash',
                'cm_firebase_token' => $withPushToken ? "fan-out-token-{$batch}-{$index}" : null,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        DB::table('users')->insert($rows);

        return DB::table('users')->where('email', 'like', $emailPrefix.'%')->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    private function seedParticipants(int $auctionId, array $userIds): void
    {
        DB::table('auction_participants')->insert(array_map(fn (int $userId): array => [
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'entry_fee_paid_status' => 'paid',
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ], $userIds));
    }

    private function placeBids(int $auctionId, array $userIds): void
    {
        DB::table('auction_bids')->insert(array_map(fn (int $userId): array => [
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'bid_amount' => 140,
            'is_withdraw_bid' => 0,
            'bid_time' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ], $userIds));
    }

    private function placeBid(int $auctionId, int $userId): int
    {
        return DB::table('auction_bids')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'bid_amount' => 150,
            'is_withdraw_bid' => 0,
            'bid_time' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

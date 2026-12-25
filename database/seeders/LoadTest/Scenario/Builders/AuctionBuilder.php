<?php

namespace Database\Seeders\LoadTest\Scenario\Builders;

use App\Enums\BusinessModule;
use Database\Seeders\LoadTest\Scenario\ImagePool;
use Database\Seeders\LoadTest\Scenario\Registry;
use Database\Seeders\LoadTest\Scenario\Vocabulary;
use Illuminate\Support\Str;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\AuctionNotificationKey;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\CommissionPaymentStatus;
use Modules\Auction\app\Enums\DeliveryStatus;
use Modules\Auction\app\Enums\ItemCondition;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\TransactionType;
use Modules\Auction\app\Enums\WalletTransactionType;
use Modules\Auction\app\Enums\WithdrawStatus;
use Modules\Auction\app\Services\New\Commission\CommissionService;

class AuctionBuilder extends Builder
{
    public const AUCTION_PRODUCT_TYPE = 'Modules\Auction\app\Models\AuctionProduct';

    private const OWNER_WEIGHTS = [OwnerType::ADMIN => 25, OwnerType::SELLER => 65, OwnerType::CUSTOMER => 10];

    private const CONDITION_WEIGHTS = [ItemCondition::NEW => 30, ItemCondition::LIKE_NEW => 25, ItemCondition::EXCELLENT => 20, ItemCondition::GOOD => 15, ItemCondition::FAIR => 10];

    private const REVIEW_WEIGHTS = ['approved' => 95, 'pending' => 3, 'rejected' => 2];

    private const SETTLED_WEIGHTS = [AuctionStatus::PURCHASE_COMPLETE => 40, AuctionStatus::DELIVERED => 25, AuctionStatus::ON_THE_WAY => 8, AuctionStatus::READY_TO_DELIVERY => 10, AuctionStatus::READY_TO_CLAIM => 17];

    private const PAID_STATUSES = [AuctionStatus::PURCHASE_COMPLETE, AuctionStatus::DELIVERED, AuctionStatus::ON_THE_WAY, AuctionStatus::READY_TO_DELIVERY];

    private const ENTRY_FEE_TYPE = 'entry_fee';

    private const CURRENCY = 'USD';

    private const CANCELED_SHARE = 0.05;

    private const SCHEDULE_WEIGHTS = ['upcoming' => 15, 'live' => 20, 'ended' => 65];

    private const TRANSLATED_SHARE = 0.4;

    private const WALLET_CREDITED_STATUSES = [AuctionStatus::PURCHASE_COMPLETE, AuctionStatus::DELIVERED];

    private const WALLET_ADJUSTMENT_REFERENCE_PREFIX = 'ADJ-';

    private const WALLET_WITHDRAW_SHARE = 0.6;

    private const TRANSLATIONS_TABLE = 'translations';

    private const PAYOUT_METHOD = 'cash';

    private const DELETE_CHUNK_SIZE = 20000;

    private array $wallets = [];

    private array $joinTimes = [];

    public function name(): string
    {
        return 'auction';
    }

    public function primaryTable(): string
    {
        return 'auction_products';
    }

    public function tables(): array
    {
        return ['auction_tags', 'auction_products', 'auction_wallets', 'auction_wallet_transactions', 'auction_product_tag', 'auction_entry_fees', 'auction_participants', 'auction_bids', 'auction_bid_logs', 'auction_transactions', 'auction_commission_payments', 'auction_withdraws', 'auction_saved_products', 'auction_notifications', 'auction_edit_histories', 'translations'];
    }

    public function plannedRowCount(): int
    {
        return $this->volume->count('auction_products') * 30;
    }

    public function isComplete(): bool
    {
        return $this->registry->generatedCount('auction_products') > 0 && $this->registry->generatedCount('auction_wallets') > 0;
    }

    public function build(): void
    {
        $this->deleteGeneratedAuctionRows();
        $this->joinTimes = $this->registry->customerJoinTimes();
        $tagIds = $this->buildTags();
        $roots = array_values(array_filter($this->registry->categories(BusinessModule::RETAIL), static fn (array $category): bool => (int) $category['position'] === 0));
        $brandIds = $this->registry->brandIds(BusinessModule::RETAIL);
        $schedules = [];

        for ($index = 0; $index < $this->volume->count('auction_products') && $roots !== []; $index++) {
            $schedules[] = $this->buildAuction(root: $this->random->pick($roots), brandIds: $brandIds, tagIds: $tagIds);
        }

        $this->buildSavedProducts($schedules);
        $this->writeWallets();
        $this->joinTimes = [];
    }

    private function deleteGeneratedAuctionRows(): void
    {
        foreach (array_diff($this->tables(), [self::TRANSLATIONS_TABLE]) as $table) {
            $this->deleteRowsAboveBaseline(table: $table, typeColumn: null);
        }

        $this->deleteRowsAboveBaseline(table: self::TRANSLATIONS_TABLE, typeColumn: 'translationable_type');
    }

    private function deleteRowsAboveBaseline(string $table, ?string $typeColumn): void
    {
        $query = $this->connection()->table($table)->where('id', '>', $this->registry->baseline($table));

        if ($typeColumn !== null) {
            $query->where($typeColumn, self::AUCTION_PRODUCT_TYPE);
        }

        while ((clone $query)->limit(self::DELETE_CHUNK_SIZE)->delete() > 0) {
            continue;
        }
    }

    private function buildTags(): array
    {
        $tagIds = [];

        for ($index = 0; $index < $this->volume->count('auction_tags'); $index++) {
            $department = $this->random->pick(Vocabulary::departmentNames());
            $tagIds[] = $this->writer->add('auction_tags', [
                'tag' => strtolower($this->random->pick(array_keys(Vocabulary::ADJECTIVES)).' '.$this->random->pick(Vocabulary::nounsOf($department))).' '.$index,
                'visit_count' => $this->random->skewedIndex(2000, 4.0),
                ...$this->timestamps($this->timeline->moment()),
            ]);
        }

        return $tagIds;
    }

    private function buildAuction(array $root, array $brandIds, array $tagIds): array
    {
        $id = $this->writer->nextId('auction_products');
        $owner = $this->pickOwner();
        $department = $this->departmentOf($root['name']);
        $noun = $this->random->pick(Vocabulary::nounsOf($department));
        $adjective = $this->random->pick(array_keys(Vocabulary::ADJECTIVES));
        $name = $this->random->pick(['Rare', 'Collector', 'Signed', 'Limited', 'Vintage', 'Mint']).' '.$adjective.' '.$noun.' Lot '.$this->random->int(1, 999);
        $schedule = $this->schedule();
        $startingPrice = $this->money($this->random->float(10, 2000));
        $increment = $this->money(max($startingPrice * $this->random->float(0.02, 0.06), 1));
        $entryFee = $this->random->chance(0.3) ? $this->random->int(2, 20) : 0;
        $entryFeeRequired = $entryFee > 0;
        $state = $this->auctionState($schedule);
        $bidding = $this->isBiddingOpen(state: $state, schedule: $schedule)
            ? $this->buildBidding(auctionId: $id, owner: $owner, startingPrice: $startingPrice, increment: $increment, entryFee: $entryFee, schedule: $schedule, isFinished: $state['is_finished'])
            : ['participants' => [], 'bids' => [], 'highest' => null];
        $winningBid = isset($bidding['highest']['is_open']) ? null : $bidding['highest'];
        $state = $this->settleState(state: $state, highestBid: $winningBid);
        $commission = $owner['type'] === OwnerType::ADMIN || $winningBid === null ? 0.0 : $this->money($winningBid['amount'] * $this->random->float(0.05, 0.12));
        $winnerAddress = $winningBid === null ? null : $this->winnerAddress($winningBid['user_id']);
        $images = $this->images->pickMany(ImagePool::AUCTION, $this->random->int(2, 4));

        $this->writer->add('auction_products', [
            'id' => $id,
            'owner_type' => $owner['type'],
            'owner_id' => $owner['id'],
            'owner_is_active' => 1,
            'shop_id' => $owner['shop_id'],
            'name' => $name,
            'details' => '<p>'.$name.' in '.str_replace('_', ' ', strtolower((string) $this->random->weighted(self::CONDITION_WEIGHTS))).' condition. Inspected before listing.</p>',
            'slug' => $this->slugify($name, $id),
            'category_id' => (int) $root['id'],
            'brand_id' => $brandIds !== [] && $this->random->chance(0.6) ? $this->random->pick($brandIds) : null,
            'product_type' => 'physical',
            'item_condition' => $this->random->weighted(self::CONDITION_WEIGHTS),
            'starting_price' => $startingPrice,
            'minimum_increment_amount' => $increment,
            'maximum_decrement_amount' => 0,
            'shipping_fee' => $this->random->int(0, 15),
            'entry_fee_required' => $entryFeeRequired ? 1 : 0,
            'return_policy' => 'No returns accepted. All sales are final.',
            'thumbnail' => $images[0],
            'thumbnail_storage_type' => self::STORAGE_PUBLIC,
            'images' => $this->json($images),
            'video_provider' => 'youtube_link',
            'youtube_video_url' => null,
            'custom_video_url' => null,
            'custom_video_url_storage_type' => self::STORAGE_PUBLIC,
            'start_time' => $this->stamp($schedule['start']),
            'end_time' => $this->stamp($schedule['end']),
            'status' => $state['approval'] === ApprovalStatus::APPROVED ? 1 : 0,
            'approval_status' => $state['approval'],
            'auction_current_status' => $state['status'],
            'is_canceled' => $state['status'] === AuctionStatus::CANCELED ? 1 : 0,
            'approved_by_admin_id' => $state['approval'] === ApprovalStatus::APPROVED && $owner['type'] !== OwnerType::ADMIN ? 1 : null,
            'approved_at' => $state['approval'] === ApprovalStatus::APPROVED ? $this->stamp($schedule['created']) : null,
            'rejected_note' => $state['approval'] === ApprovalStatus::REJECTED ? 'Images are blurry. Please upload clear photos.' : null,
            'winner_user_id' => $winningBid['user_id'] ?? null,
            'winning_bid_id' => $winningBid['id'] ?? null,
            'admin_commission' => $commission,
            'admin_commission_given' => $this->isCommissionGiven(status: $state['status'], commission: $commission) ? 1 : 0,
            'admin_commission_paid' => $this->isCommissionGiven(status: $state['status'], commission: $commission) ? $commission : 0,
            'total_tax_amount' => 0,
            'tax_type' => null,
            'delivery_status' => $state['delivery_status'],
            'shipping_address_id' => $winnerAddress['id'] ?? null,
            'shipping_address_info' => $winnerAddress === null ? null : $this->json($winnerAddress),
            'billing_address_id' => $winnerAddress['id'] ?? null,
            'billing_address_info' => $winnerAddress === null ? null : $this->json($winnerAddress),
            'billing_same_as_shipping' => $winnerAddress === null ? 0 : 1,
            'claim_note' => null,
            'tracking_url' => $state['delivery_status'] === DeliveryStatus::ON_THE_WAY ? 'https://tracking.loadtest.test/'.$id : null,
            'current_highest_bid_amount' => $bidding['highest']['amount'] ?? 0,
            'total_bids' => count($bidding['bids']),
            'total_participants' => count($bidding['participants']),
            'total_views' => count($bidding['participants']) * $this->random->int(8, 50) + $this->random->int(0, 40),
            'is_relaunched' => 0,
            'relaunch_count' => 0,
            'went_live_notified_at' => $schedule['start'] <= $this->timeline->now() && $state['approval'] === ApprovalStatus::APPROVED ? $this->stamp($schedule['start']) : null,
            ...$this->timestamps($schedule['created'], min(max($schedule['end'], $schedule['created']), $this->timeline->now())),
        ]);

        $this->buildSatellites(auctionId: $id, owner: $owner, name: $name, department: $department, noun: $noun, adjective: $adjective, tagIds: $tagIds, schedule: $schedule, entryFee: $entryFee, state: $state, bidding: $bidding, commission: $commission);

        return ['id' => $id, 'start' => $schedule['start'], 'end' => $schedule['end'], 'is_saveable' => $state['approval'] === ApprovalStatus::APPROVED && $schedule['start'] <= $this->timeline->now()];
    }

    private function isBiddingOpen(array $state, array $schedule): bool
    {
        return $state['approval'] === ApprovalStatus::APPROVED
            && ! in_array($state['status'], [AuctionStatus::UPCOMING, ApprovalStatus::PENDING], true)
            && $schedule['start'] <= $this->timeline->now();
    }

    private function isCommissionGiven(string $status, float $commission): bool
    {
        return $commission > 0 && in_array($status, self::WALLET_CREDITED_STATUSES, true);
    }

    private function getOwnerReceiver(array $owner): array
    {
        return ['id' => $owner['type'] === OwnerType::ADMIN ? 0 : $owner['id'], 'type' => $owner['type']];
    }

    private function pickOwner(): array
    {
        $type = (string) $this->random->weighted(self::OWNER_WEIGHTS);
        $sellers = $this->registry->approvedSellers();
        $customers = $this->registry->customerIds();

        if ($type === OwnerType::SELLER && $sellers !== []) {
            $seller = $sellers[$this->random->skewedIndex(count($sellers), 2.0)];

            return ['type' => OwnerType::SELLER, 'id' => $seller['id'], 'shop_id' => $seller['shop_id']];
        }

        if ($type === OwnerType::CUSTOMER && $customers !== []) {
            return ['type' => OwnerType::CUSTOMER, 'id' => $this->random->pick($customers), 'shop_id' => null];
        }

        return ['type' => OwnerType::ADMIN, 'id' => Registry::ADMIN_SELLER_ID, 'shop_id' => $this->registry->adminShopId()];
    }

    private function departmentOf(string $rootName): string
    {
        foreach (Vocabulary::departmentNames() as $department) {
            if (str_contains($rootName, $department)) {
                return $department;
            }
        }

        return Vocabulary::departmentNames()[0];
    }

    private function schedule(): array
    {
        $durationDays = $this->random->int(3, 15);
        $start = match ($this->random->weighted(self::SCHEDULE_WEIGHTS)) {
            'upcoming' => $this->timeline->now() + $this->random->int(1, 20) * 86400,
            'live' => $this->timeline->now() - $this->random->int(1, $durationDays * 86400 - 3600),
            default => min($this->timeline->moment(), $this->timeline->now() - ($durationDays + 1) * 86400),
        };
        $end = $start + $durationDays * 86400;

        return ['start' => $start, 'end' => $end, 'created' => min($start - $this->random->int(1, 7) * 86400, $this->timeline->now())];
    }

    private function auctionState(array $schedule): array
    {
        $now = $this->timeline->now();
        $approval = (string) $this->random->weighted(self::REVIEW_WEIGHTS);
        $state = ['approval' => $approval, 'status' => ApprovalStatus::PENDING, 'is_finished' => false, 'delivery_status' => null];

        if ($approval !== ApprovalStatus::APPROVED) {
            return $state;
        }

        if ($this->random->chance(self::CANCELED_SHARE)) {
            return [...$state, 'status' => AuctionStatus::CANCELED];
        }

        return match (true) {
            $schedule['start'] > $now => [...$state, 'status' => AuctionStatus::UPCOMING],
            $schedule['end'] > $now => [...$state, 'status' => AuctionStatus::LIVE],
            default => [...$state, 'status' => AuctionStatus::FINALIZING, 'is_finished' => true],
        };
    }

    private function settleState(array $state, ?array $highestBid): array
    {
        if ($state['status'] !== AuctionStatus::FINALIZING) {
            return $state;
        }

        if ($highestBid === null) {
            return [...$state, 'status' => AuctionStatus::UNSOLD];
        }

        $status = (string) $this->random->weighted(self::SETTLED_WEIGHTS);
        $deliveryStatus = match ($status) {
            AuctionStatus::READY_TO_DELIVERY => DeliveryStatus::READY_TO_DELIVERY,
            AuctionStatus::ON_THE_WAY => DeliveryStatus::ON_THE_WAY,
            AuctionStatus::DELIVERED, AuctionStatus::PURCHASE_COMPLETE => DeliveryStatus::DELIVERED,
            default => null,
        };

        return [...$state, 'status' => $status, 'delivery_status' => $deliveryStatus];
    }

    private function buildBidding(int $auctionId, array $owner, float $startingPrice, float $increment, int $entryFee, array $schedule, bool $isFinished): array
    {
        $customers = $this->registry->customerIds();
        $participantCount = $this->random->chance(0.15) ? 0 : 1 + $this->random->skewedIndex(30, 2.2);
        $biddingEnd = min($schedule['end'], $this->timeline->now());
        $ownerCustomerId = $owner['type'] === OwnerType::CUSTOMER ? $owner['id'] : null;
        $userIds = array_values(array_filter(
            $this->random->pickMany($customers, $participantCount),
            fn (int $userId): bool => $userId !== $ownerCustomerId && ($this->joinTimes[$userId] ?? 0) <= $biddingEnd,
        ));
        $participants = [];

        foreach ($userIds as $userId) {
            $joinedAt = $this->timeline->between(max($schedule['start'], $this->joinTimes[$userId] ?? 0), $biddingEnd);
            $participants[$userId] = ['joined_at' => $joinedAt, 'participant_id' => $this->addParticipant(auctionId: $auctionId, userId: $userId, entryFee: $entryFee, joinedAt: $joinedAt)];
        }

        $bids = [];
        $amount = $startingPrice;
        $highest = null;
        $bidCount = $participants === [] ? 0 : count($participants) + $this->random->int(0, count($participants) * 2);
        $at = $schedule['start'];

        for ($bid = 0; $bid < $bidCount; $bid++) {
            $userId = (int) $this->random->pick(array_keys($participants));
            $at = $this->timeline->between(max($at, $participants[$userId]['joined_at']), $biddingEnd);
            $amount = $this->money($amount + $increment * $this->random->int(1, 3));
            $isWithdrawn = $bid < $bidCount - 1 && $this->random->chance(0.03);
            $bidId = $this->writer->add('auction_bids', [
                'auction_product_id' => $auctionId,
                'user_id' => $userId,
                'bid_amount' => $amount,
                'is_auto_bid' => $this->random->chance(0.1) ? 1 : 0,
                'is_withdraw_bid' => $isWithdrawn ? 1 : 0,
                'is_rollback_bid' => 0,
                'bid_time' => $this->stamp($at),
                'claim_start_time' => $isFinished && $bid === $bidCount - 1 ? $this->stamp($schedule['end']) : null,
                ...$this->timestamps($at),
            ]);

            $this->writer->add('auction_bid_logs', [
                'auction_product_id' => $auctionId,
                'user_id' => $userId,
                'bid_amount' => $amount,
                'previous_highest_bid' => $highest['amount'] ?? 0,
                ...$this->timestamps($at),
            ]);

            $this->notifyBid(auctionId: $auctionId, owner: $owner, bidId: $bidId, bidderId: $userId, previousHighest: $highest, at: $at);
            $bids[] = $bidId;

            if (! $isWithdrawn) {
                $highest = ['id' => $bidId, 'user_id' => $userId, 'amount' => $amount, 'at' => $at];
            }
        }

        return ['participants' => $participants, 'bids' => $bids, 'highest' => $isFinished ? $highest : ($highest === null ? null : [...$highest, 'is_open' => true])];
    }

    private function addParticipant(int $auctionId, int $userId, int $entryFee, int $joinedAt): int
    {
        $entryFeeRequired = $entryFee > 0;
        $method = $entryFeeRequired ? $this->random->pick(['wallet', 'offline_payment', 'ssl_commerz']) : null;
        $fee = $entryFee;
        $participantId = $this->writer->add('auction_participants', [
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'entry_fee_paid_status' => $entryFeeRequired ? PaymentStatus::PAID : PaymentStatus::UNPAID,
            'entry_fee_paid_amount' => $fee,
            'entry_fee_payment_method' => $method,
            'entry_fee_payment_status' => $entryFeeRequired ? PaymentStatus::VERIFIED : PaymentStatus::PENDING,
            'entry_fee_denied_note' => null,
            'joined_at' => $this->stamp($joinedAt),
            'transaction_id' => null,
            ...$this->timestamps($joinedAt),
        ]);

        if ($entryFeeRequired) {
            $this->addTransaction(auctionId: $auctionId, userId: $userId, bidId: null, type: self::ENTRY_FEE_TYPE, amount: (float) $fee, method: $method, at: $joinedAt);
        }

        return $participantId;
    }

    private function notifyBid(int $auctionId, array $owner, int $bidId, int $bidderId, ?array $previousHighest, int $at): void
    {
        if ($this->random->chance(0.3)) {
            $receiver = $this->getOwnerReceiver($owner);
            $this->addNotification(auctionId: $auctionId, receiverId: $receiver['id'], receiverType: $receiver['type'], senderId: $bidderId, type: AuctionNotificationKey::NEW_BID, dedupeKey: $auctionId.':'.$receiver['id'].':'.AuctionNotificationKey::NEW_BID.':'.$bidId, at: $at);
        }

        if ($previousHighest !== null && $previousHighest['user_id'] !== $bidderId && $this->random->chance(0.6)) {
            $this->addNotification(auctionId: $auctionId, receiverId: $previousHighest['user_id'], receiverType: OwnerType::CUSTOMER, senderId: $bidderId, type: AuctionNotificationKey::OUTBID, dedupeKey: $auctionId.':'.$previousHighest['user_id'].':'.AuctionNotificationKey::OUTBID.':'.$bidId, at: $at);
        }
    }

    private function addNotification(int $auctionId, int $receiverId, string $receiverType, ?int $senderId, string $type, string $dedupeKey, int $at): void
    {
        $this->writer->add('auction_notifications', [
            'auction_product_id' => $auctionId,
            'user_id' => $receiverType === OwnerType::ADMIN ? null : $receiverId,
            'sender_id' => $senderId,
            'sender_type' => $senderId === null ? 'system' : OwnerType::CUSTOMER,
            'receiver_id' => $receiverType === OwnerType::ADMIN ? null : $receiverId,
            'receiver_type' => $receiverType,
            'type' => $type,
            'dedupe_key' => $dedupeKey,
            'message' => str_replace('_', ' ', ucfirst(str_replace('auction_', '', $type))),
            'is_read' => $this->timeline->ageInDays($at) > 3 ? 1 : 0,
            ...$this->timestamps($at),
        ]);
    }

    private function addTransaction(?int $auctionId, int $userId, ?int $bidId, string $type, float $amount, ?string $method, int $at, ?array $paymentInfo = null): void
    {
        $this->writer->add('auction_transactions', [
            'transaction_id' => (string) Str::uuid(),
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'bid_id' => $bidId,
            'type' => $type,
            'amount' => $amount,
            'currency_code' => self::CURRENCY,
            'payment_method' => $method ?? 'wallet',
            'payment_info' => $paymentInfo !== null ? $this->json($paymentInfo) : ($method === 'offline_payment' ? $this->json(['amount' => (string) $amount, 'method_id' => 1, 'reference' => strtoupper($this->random->token(8)), 'method_name' => 'Bank Payment']) : null),
            'payment_status' => PaymentStatus::PAID,
            'transaction_ref' => strtoupper($this->random->token(10)),
            ...$this->timestamps($at),
        ]);
    }

    private function winnerAddress(int $userId): ?array
    {
        $addresses = $this->registry->addressesByCustomer()[$userId] ?? [];

        return $addresses === [] ? null : $addresses[0];
    }

    private function buildSatellites(int $auctionId, array $owner, string $name, string $department, string $noun, string $adjective, array $tagIds, array $schedule, int $entryFee, array $state, array $bidding, float $commission): void
    {
        foreach ($this->random->pickMany($tagIds, $this->random->int(1, 3)) as $tagId) {
            $this->writer->add('auction_product_tag', ['auction_product_id' => $auctionId, 'tag_id' => $tagId, ...$this->timestamps($schedule['created'])]);
        }

        if ($entryFee > 0) {
            $this->writer->add('auction_entry_fees', ['auction_product_id' => $auctionId, 'fee_amount' => $entryFee, 'currency' => self::CURRENCY, 'is_required' => 1, ...$this->timestamps($schedule['created'])]);
        }

        $this->writer->add('auction_edit_histories', [
            'auction_product_id' => $auctionId,
            'user_id' => $owner['id'],
            'user_type' => $owner['type'],
            'type' => 'create',
            'previous_user_id' => null,
            'meta' => null,
            ...$this->timestamps($schedule['created']),
        ]);

        if ($state['approval'] === ApprovalStatus::APPROVED && $schedule['start'] <= $this->timeline->now()) {
            $receiver = $this->getOwnerReceiver($owner);
            $this->addNotification(auctionId: $auctionId, receiverId: $receiver['id'], receiverType: $receiver['type'], senderId: null, type: AuctionNotificationKey::WENT_LIVE, dedupeKey: $auctionId.':'.$receiver['id'].':'.AuctionNotificationKey::WENT_LIVE, at: $schedule['start']);
        }

        if ($this->random->chance(self::TRANSLATED_SHARE)) {
            $this->buildTranslations(auctionId: $auctionId, department: $department, noun: $noun, adjective: $adjective);
        }

        $highest = $bidding['highest'];

        if ($highest === null || isset($highest['is_open'])) {
            return;
        }

        $this->settleWinner(auctionId: $auctionId, owner: $owner, highest: $highest, state: $state, schedule: $schedule, commission: $commission);
    }

    private function settleWinner(int $auctionId, array $owner, array $highest, array $state, array $schedule, float $commission): void
    {
        $settledAt = $this->timeline->plusHours($schedule['end'], 2, 72);
        $this->addNotification(auctionId: $auctionId, receiverId: $highest['user_id'], receiverType: OwnerType::CUSTOMER, senderId: null, type: AuctionNotificationKey::WON, dedupeKey: $auctionId.':'.$highest['user_id'].':'.AuctionNotificationKey::WON, at: $schedule['end']);
        $this->writer->add('auction_edit_histories', [
            'auction_product_id' => $auctionId,
            'user_id' => $highest['user_id'],
            'user_type' => OwnerType::CUSTOMER,
            'type' => 'win',
            'previous_user_id' => null,
            'meta' => $this->json(['bid_id' => $highest['id'], 'amount' => $highest['amount']]),
            ...$this->timestamps($schedule['end']),
        ]);

        if (! in_array($state['status'], self::PAID_STATUSES, true)) {
            return;
        }

        $this->addTransaction(auctionId: $auctionId, userId: $highest['user_id'], bidId: $highest['id'], type: TransactionType::AUCTION_PAYMENT, amount: $highest['amount'], method: $this->random->pick(['wallet', 'ssl_commerz', 'offline_payment']), at: $settledAt);

        if ($owner['type'] === OwnerType::ADMIN || ! in_array($state['status'], self::WALLET_CREDITED_STATUSES, true)) {
            return;
        }

        $this->settleOwnerWallet(owner: $owner, auctionId: $auctionId, amount: $highest['amount'], commission: $commission, at: $settledAt);
    }

    private function settleOwnerWallet(array $owner, int $auctionId, float $amount, float $commission, int $at): void
    {
        $this->recordWalletMove(owner: $owner, type: WalletTransactionType::DELIVERY_CREDIT, auctionBalanceChange: $amount, withdrawableChange: 0.0, credit: $amount, at: $at, auctionId: $auctionId, creditKey: WalletTransactionType::DELIVERY_CREDIT.':'.$auctionId);
        $adjustedAt = $this->timeline->plusHours($at, 1, 72);
        $reference = self::WALLET_ADJUSTMENT_REFERENCE_PREFIX.strtoupper($this->random->token(20));
        $commission = min($commission, $amount);

        if ($commission > 0) {
            $this->recordWalletMove(owner: $owner, type: WalletTransactionType::COMMISSION_ADJUSTMENT, auctionBalanceChange: -$commission, withdrawableChange: 0.0, debit: $commission, at: $adjustedAt, auctionId: $auctionId, reference: $reference);
            $this->addCommissionAllocation(auctionId: $auctionId, owner: $owner, amount: $commission, reference: $reference, at: $adjustedAt);
        }

        $this->moveAdjustedBalance(owner: $owner, amount: $this->money($amount - $commission), reference: $reference, at: $adjustedAt);
    }

    private function addCommissionAllocation(int $auctionId, array $owner, float $amount, string $reference, int $at): void
    {
        $this->writer->add('auction_commission_payments', [
            'auction_product_id' => $auctionId,
            'owner_type' => $owner['type'],
            'owner_id' => $owner['id'],
            'amount' => $amount,
            'payment_method' => CommissionService::METHOD_WALLET_ADJUSTMENT,
            'payment_info' => $this->json([CommissionService::PAYMENT_INFO_ALLOCATION_REFERENCE => $reference]),
            'payment_status' => CommissionPaymentStatus::PAID,
            'transaction_ref' => $reference,
            ...$this->timestamps($at),
        ]);
    }

    private function moveAdjustedBalance(array $owner, float $amount, string $reference, int $at): void
    {
        if ($amount <= 0) {
            return;
        }

        if ($owner['type'] === OwnerType::SELLER) {
            $this->recordWalletMove(owner: $owner, type: WalletTransactionType::MOVED_TO_SELLER_WALLET, auctionBalanceChange: -$amount, withdrawableChange: 0.0, debit: $amount, at: $at, reference: $reference);

            return;
        }

        $this->recordWalletMove(owner: $owner, type: WalletTransactionType::MOVED_TO_WITHDRAWABLE, auctionBalanceChange: -$amount, withdrawableChange: $amount, credit: $amount, at: $at, reference: $reference);

        if ($this->random->chance(self::WALLET_WITHDRAW_SHARE)) {
            $this->buildWalletWithdraw(owner: $owner, amount: $amount, at: $this->timeline->plusHours($at, 1, 96));
        }
    }

    private function buildWalletWithdraw(array $owner, float $amount, int $at): void
    {
        $status = (string) $this->random->weighted([WithdrawStatus::APPROVED => 70, WithdrawStatus::PENDING => 20, WithdrawStatus::DENIED_STATUS => 10]);
        $withdrawId = $this->writer->add('auction_withdraws', [
            'owner_type' => $owner['type'],
            'owner_id' => $owner['id'],
            'auction_product_id' => null,
            'amount' => $amount,
            'commission_amount' => 0,
            'withdrawal_method_id' => $this->registry->withdrawalMethodId(),
            'withdrawal_method_fields' => $this->json(['account_number' => (string) $this->random->int(100000000, 999999999)]),
            'transaction_note' => null,
            'request_time' => $this->stamp($at),
            'status' => $status,
            ...$this->timestamps($at),
        ]);
        $this->wallets[$owner['type'].':'.$owner['id']]['pending_withdraw'] += $amount;
        $this->recordWalletMove(owner: $owner, type: WalletTransactionType::WITHDRAW_REQUESTED, auctionBalanceChange: 0.0, withdrawableChange: -$amount, debit: $amount, at: $at, reference: (string) $withdrawId);

        if ($status === WithdrawStatus::PENDING) {
            return;
        }

        $isApproved = $status === WithdrawStatus::APPROVED;
        $decidedAt = $this->timeline->plusHours($at, 6, 96);
        $wallet = &$this->wallets[$owner['type'].':'.$owner['id']];
        $wallet['pending_withdraw'] -= $amount;
        $wallet['withdrawn'] += $isApproved ? $amount : 0.0;
        unset($wallet);
        $this->recordWalletMove(owner: $owner, type: $isApproved ? WalletTransactionType::WITHDRAW_APPROVED : WalletTransactionType::WITHDRAW_DENIED, auctionBalanceChange: 0.0, withdrawableChange: $isApproved ? 0.0 : $amount, debit: $isApproved ? $amount : 0.0, credit: $isApproved ? 0.0 : $amount, at: $decidedAt, reference: (string) $withdrawId);

        if ($isApproved) {
            $this->addTransaction(auctionId: null, userId: $owner['id'], bidId: null, type: TransactionType::WITHDRAW_PAYOUT, amount: $amount, method: self::PAYOUT_METHOD, at: $decidedAt, paymentInfo: ['info' => null, 'owner_type' => $owner['type']]);
        }
    }

    private function recordWalletMove(array $owner, string $type, float $auctionBalanceChange, float $withdrawableChange, int $at, float $debit = 0.0, float $credit = 0.0, ?int $auctionId = null, ?string $reference = null, ?string $creditKey = null): void
    {
        $key = $owner['type'].':'.$owner['id'];
        $this->wallets[$key] ??= ['id' => $this->writer->nextId('auction_wallets') + count($this->wallets), 'owner_type' => $owner['type'], 'owner_id' => $owner['id'], 'auction_balance' => 0.0, 'withdrawable_balance' => 0.0, 'pending_withdraw' => 0.0, 'withdrawn' => 0.0, 'total_earning' => 0.0, 'created_at' => $at, 'updated_at' => $at];
        $wallet = &$this->wallets[$key];
        $wallet['auction_balance'] = $this->money($wallet['auction_balance'] + $auctionBalanceChange);
        $wallet['withdrawable_balance'] = $this->money($wallet['withdrawable_balance'] + $withdrawableChange);
        $wallet['total_earning'] += $type === WalletTransactionType::DELIVERY_CREDIT ? $credit : 0.0;
        $wallet['updated_at'] = max($wallet['updated_at'], $at);

        $this->writer->add('auction_wallet_transactions', [
            'auction_wallet_id' => $wallet['id'],
            'owner_type' => $owner['type'],
            'owner_id' => $owner['id'],
            'type' => $type,
            'auction_product_id' => $auctionId,
            'debit' => $debit,
            'credit' => $credit,
            'auction_balance_after' => $wallet['auction_balance'],
            'withdrawable_balance_after' => $wallet['withdrawable_balance'],
            'reference' => $reference,
            'credit_key' => $creditKey,
            ...$this->timestamps($at),
        ]);
        unset($wallet);
    }

    private function writeWallets(): void
    {
        foreach ($this->wallets as $wallet) {
            $this->writer->add('auction_wallets', [
                ...$wallet,
                'pending_withdraw' => $this->money($wallet['pending_withdraw']),
                'withdrawn' => $this->money($wallet['withdrawn']),
                'total_earning' => $this->money($wallet['total_earning']),
                ...$this->timestamps($wallet['created_at'], $wallet['updated_at']),
            ]);
        }

        $this->wallets = [];
    }

    private function buildTranslations(int $auctionId, string $department, string $noun, string $adjective): void
    {
        foreach (Vocabulary::LOCALES as $locale) {
            $localName = Vocabulary::translateAdjective($adjective, $locale).' '.Vocabulary::translateNoun($department, $noun, $locale);

            foreach (['name' => $localName, 'details' => '<p>'.$localName.'</p>'] as $key => $value) {
                $this->writer->add('translations', [
                    'translationable_type' => self::AUCTION_PRODUCT_TYPE,
                    'translationable_id' => $auctionId,
                    'locale' => $locale,
                    'key' => $key,
                    'value' => $value,
                ]);
            }
        }
    }

    private function buildSavedProducts(array $schedules): void
    {
        $customerIds = $this->registry->customerIds();
        $auctions = array_values(array_filter($schedules, static fn (array $schedule): bool => $schedule['is_saveable']));
        $seen = [];
        $target = $this->volume->count('auction_saved_products');
        $attempts = 0;

        while (count($seen) < $target && $auctions !== [] && $customerIds !== [] && $attempts++ < $target * 3) {
            $auction = $auctions[$this->random->skewedIndex(count($auctions), 1.5)];
            $userId = $this->random->pick($customerIds);
            $earliest = max($auction['start'], $this->joinTimes[$userId] ?? 0);

            if (isset($seen[$auction['id'].':'.$userId]) || $earliest > $this->timeline->now()) {
                continue;
            }

            $seen[$auction['id'].':'.$userId] = true;
            $savedAt = $this->timeline->between($earliest, min(max($auction['end'], $earliest), $this->timeline->now()));
            $this->writer->add('auction_saved_products', ['auction_product_id' => $auction['id'], 'user_id' => $userId, ...$this->timestamps($savedAt)]);
        }
    }
}

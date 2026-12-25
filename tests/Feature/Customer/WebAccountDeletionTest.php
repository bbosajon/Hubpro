<?php

namespace Tests\Feature\Customer;

use App\Models\User;
use App\Utils\RequestMemo;
use Devrabiul\ToastMagic\ToastMagic;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\CommissionPaymentStatus;
use Modules\Auction\app\Enums\DeliveryStatus;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Services\New\Commission\CommissionService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

class WebAccountDeletionTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use SeedsAuctions;

    private const AUCTION_MODULE = 'Auction';

    private const AUCTION_PUBLISHED_STATUS_MEMO_KEY = 'module:addon-published-status:Auction';

    private const COMMISSION = 12.5;

    private const ENDED = ['start_time' => '2026-01-01 10:00:00', 'end_time' => '2026-01-02 10:00:00'];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        RequestMemo::flush();

        parent::tearDown();
    }

    public function test_customer_without_auction_obligations_is_deleted_while_auction_is_enabled(): void
    {
        $this->skipUnlessAuctionPublished();

        $customer = $this->customer();

        $this->deleteAccount(customer: $customer)->assertRedirect(route('home'));

        $this->assertDatabaseMissing('users', ['id' => $customer->id]);
        $this->assertGuest('customer');
    }

    public function test_active_bid_blocks_deletion_while_auction_is_enabled(): void
    {
        $this->skipUnlessAuctionPublished();

        $customer = $this->customer();
        $this->placeBid(auctionId: $this->seedAuction()->id, userId: $customer->id);

        $this->deleteAccount(customer: $customer)->assertRedirect(route('user-account'));

        $this->assertWarningToastShown(blockingReason: 'response.account_delete_auction_active');
        $this->assertDatabaseHas('users', ['id' => $customer->id]);
        $this->assertAuthenticatedAs($customer, 'customer');
    }

    public function test_unpaid_winner_claim_is_reported_as_an_active_auction_while_auction_is_enabled(): void
    {
        $this->skipUnlessAuctionPublished();

        $customer = $this->customer();
        $this->seedAuction([
            'winner_user_id' => $customer->id,
            'start_time' => now()->subDays(2),
            'end_time' => now()->subDay(),
            'auction_current_status' => AuctionStatus::READY_TO_CLAIM,
        ]);

        $this->deleteAccount(customer: $customer)->assertRedirect(route('user-account'));

        $this->assertWarningToastShown(blockingReason: 'response.account_delete_auction_active');
        $this->assertDatabaseHas('users', ['id' => $customer->id]);
    }

    public function test_won_auction_awaiting_delivery_blocks_deletion_while_auction_is_enabled(): void
    {
        $this->skipUnlessAuctionPublished();

        $customer = $this->customer();
        $this->seedAuction([
            'winner_user_id' => $customer->id,
            'start_time' => now()->subDays(3),
            'end_time' => now()->subDays(2),
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            'delivery_status' => DeliveryStatus::ON_THE_WAY,
        ]);

        $this->deleteAccount(customer: $customer)->assertRedirect(route('user-account'));

        $this->assertWarningToastShown(blockingReason: 'response.account_delete_auction_delivery_pending');
        $this->assertDatabaseHas('users', ['id' => $customer->id]);
    }

    public static function undeliveredStages(): array
    {
        return [
            'ready to deliver' => [AuctionStatus::READY_TO_DELIVERY, DeliveryStatus::READY_TO_DELIVERY],
            'on the way' => [AuctionStatus::ON_THE_WAY, DeliveryStatus::ON_THE_WAY],
        ];
    }

    #[DataProvider('undeliveredStages')]
    public function test_owned_auction_sold_but_not_delivered_blocks_deletion_at_every_delivery_stage(string $storedStatus, string $deliveryStatus): void
    {
        $this->skipUnlessAuctionPublished();

        $customer = $this->customer();
        $this->customerAuction(owner: $customer, overrides: [
            'winner_user_id' => $this->customer()->id,
            'auction_current_status' => $storedStatus,
            'delivery_status' => $deliveryStatus,
            'admin_commission_given' => 1,
        ]);

        $this->deleteAccount(customer: $customer)->assertRedirect(route('user-account'));

        $this->assertWarningToastShown(blockingReason: 'response.account_delete_auction_fulfillment_pending');
        $this->assertDatabaseHas('users', ['id' => $customer->id]);
    }

    #[DataProvider('undeliveredStages')]
    public function test_won_auction_not_yet_delivered_blocks_deletion_at_every_delivery_stage(string $storedStatus, string $deliveryStatus): void
    {
        $this->skipUnlessAuctionPublished();

        $customer = $this->customer();
        $this->seedAuction([
            ...self::ENDED,
            'winner_user_id' => $customer->id,
            'auction_current_status' => $storedStatus,
            'delivery_status' => $deliveryStatus,
        ]);

        $this->deleteAccount(customer: $customer)->assertRedirect(route('user-account'));

        $this->assertWarningToastShown(blockingReason: 'response.account_delete_auction_delivery_pending');
        $this->assertDatabaseHas('users', ['id' => $customer->id]);
    }

    public function test_unpaid_commission_on_an_unsold_or_cancelled_auction_does_not_block_deletion(): void
    {
        $this->skipUnlessAuctionPublished();

        $customer = $this->customer();
        $this->customerAuction(owner: $customer, overrides: ['auction_current_status' => AuctionStatus::UNSOLD, 'admin_commission_given' => 0]);
        $this->customerAuction(owner: $customer, overrides: ['auction_current_status' => AuctionStatus::CANCELED, 'is_canceled' => 1, 'admin_commission_given' => 0]);

        $this->deleteAccount(customer: $customer)->assertRedirect(route('home'));

        $this->assertDatabaseMissing('users', ['id' => $customer->id]);
    }

    public function test_unpaid_commission_on_a_delivered_sale_blocks_deletion(): void
    {
        $this->skipUnlessAuctionPublished();

        $customer = $this->customer();
        $this->customerAuction(owner: $customer, overrides: [
            'winner_user_id' => $this->customer()->id,
            'auction_current_status' => AuctionStatus::DELIVERED,
            'delivery_status' => DeliveryStatus::DELIVERED,
            'admin_commission_given' => 0,
        ]);

        $this->deleteAccount(customer: $customer)->assertRedirect(route('user-account'));

        $this->assertWarningToastShown(blockingReason: 'response.account_delete_auction_commission_unsettled');
        $this->assertDatabaseHas('users', ['id' => $customer->id]);
    }

    public function test_offline_commission_payment_in_review_blocks_deletion(): void
    {
        $this->skipUnlessAuctionPublished();

        $customer = $this->customer();
        $auctionId = $this->deliveredSettledAuction(owner: $customer);
        $this->commissionPayment(owner: $customer, auctionId: $auctionId, status: CommissionPaymentStatus::PENDING);

        $this->deleteAccount(customer: $customer)->assertRedirect(route('user-account'));

        $this->assertWarningToastShown(blockingReason: 'response.account_delete_auction_commission_in_review');
        $this->assertDatabaseHas('users', ['id' => $customer->id]);
    }

    public function test_delivered_and_settled_auctions_allow_deletion(): void
    {
        $this->skipUnlessAuctionPublished();

        $customer = $this->customer();
        $this->deliveredSettledAuction(owner: $customer);
        $this->seedAuction([
            ...self::ENDED,
            'winner_user_id' => $customer->id,
            'auction_current_status' => AuctionStatus::DELIVERED,
            'delivery_status' => DeliveryStatus::DELIVERED,
        ]);

        $this->deleteAccount(customer: $customer)->assertRedirect(route('home'));

        $this->assertDatabaseMissing('users', ['id' => $customer->id]);
    }

    public function test_approved_offline_commission_payment_does_not_block_deletion(): void
    {
        $this->skipUnlessAuctionPublished();

        $customer = $this->customer();
        $auctionId = $this->deliveredSettledAuction(owner: $customer);
        $this->commissionPayment(owner: $customer, auctionId: $auctionId, status: CommissionPaymentStatus::APPROVED);

        $this->deleteAccount(customer: $customer)->assertRedirect(route('home'));

        $this->assertDatabaseMissing('users', ['id' => $customer->id]);
    }

    public function test_auction_obligations_are_ignored_while_auction_is_disabled(): void
    {
        $customer = $this->customer();

        if (getCheckAddonPublishedStatus(moduleName: self::AUCTION_MODULE)) {
            $this->placeBid(auctionId: $this->seedAuction()->id, userId: $customer->id);
        }

        RequestMemo::flush();
        RequestMemo::remember(key: self::AUCTION_PUBLISHED_STATUS_MEMO_KEY, resolver: fn (): int => 0);

        $this->deleteAccount(customer: $customer)->assertRedirect(route('home'));

        $this->assertDatabaseMissing('users', ['id' => $customer->id]);
    }

    private function deleteAccount(User $customer): TestResponse
    {
        return $this->actingAs($customer, 'customer')
            ->from(route('user-account'))
            ->post(route('account-delete', ['id' => $customer->id]));
    }

    private function assertWarningToastShown(string $blockingReason): void
    {
        $toasts = collect(session(ToastMagic::SESSION_KEY, []));

        $this->assertSame(['warning'], $toasts->pluck('type')->all());
        $this->assertSame([config($blockingReason.'.message')], $toasts->pluck('message')->all());
    }

    private function skipUnlessAuctionPublished(): void
    {
        if (! getCheckAddonPublishedStatus(moduleName: self::AUCTION_MODULE)) {
            $this->markTestSkipped('Auction addon is not published.');
        }
    }

    private function customer(): User
    {
        return User::query()->create([
            'f_name' => 'Deletion',
            'l_name' => 'Customer',
            'phone' => '0160000'.random_int(1000, 9999),
            'email' => 'web-account-deletion-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
            'is_active' => 1,
        ]);
    }

    private function placeBid(int $auctionId, int $userId): void
    {
        DB::table('auction_bids')->insert([
            'auction_product_id' => $auctionId,
            'user_id' => $userId,
            'bid_amount' => 150,
            'is_withdraw_bid' => 0,
            'bid_time' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function customerAuction(User $owner, array $overrides = []): int
    {
        return $this->seedAuction([
            ...self::ENDED,
            'owner_type' => OwnerType::CUSTOMER,
            'owner_id' => $owner->id,
            'admin_commission' => self::COMMISSION,
            ...$overrides,
        ])->id;
    }

    private function deliveredSettledAuction(User $owner): int
    {
        return $this->customerAuction(owner: $owner, overrides: [
            'winner_user_id' => $this->customer()->id,
            'auction_current_status' => AuctionStatus::DELIVERED,
            'delivery_status' => DeliveryStatus::DELIVERED,
            'admin_commission_given' => 1,
        ]);
    }

    private function commissionPayment(User $owner, int $auctionId, string $status): void
    {
        DB::table('auction_commission_payments')->insert([
            'auction_product_id' => $auctionId,
            'owner_type' => OwnerType::CUSTOMER,
            'owner_id' => $owner->id,
            'amount' => self::COMMISSION,
            'payment_method' => CommissionService::METHOD_OFFLINE,
            'payment_status' => $status,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

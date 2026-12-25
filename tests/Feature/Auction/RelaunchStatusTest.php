<?php

namespace Tests\Feature\Auction;

use App\Models\Admin;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\ItemCondition;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\ProductStatus;
use Modules\Auction\app\Models\AuctionProduct;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\Concerns\SeedsMobileAuth;
use Tests\Feature\Contract\ContractTestCase;

class RelaunchStatusTest extends ContractTestCase
{
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;
    use SeedsAuctions;
    use SeedsMobileAuth;

    private const OWNER_SELLER = 'seller';

    private const OWNER_CUSTOMER = 'customer';

    protected string $apiPrefix = 'api/v6';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Storage::fake('public');
        $this->rememberLanguageFiles();
        $this->putAuctionSetting(type: 'active_auction_for_customer', value: 1);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public static function owners(): array
    {
        return [
            'vendor' => [self::OWNER_SELLER],
            'customer' => [self::OWNER_CUSTOMER],
        ];
    }

    public static function postedStatuses(): array
    {
        $cases = [];

        foreach (self::owners() as $ownerLabel => [$owner]) {
            foreach (['active' => 1, 'inactive' => 0, 'empty' => '', 'omitted' => null] as $statusLabel => $status) {
                $cases["{$ownerLabel} posting {$statusLabel} status"] = [$owner, $status];
            }
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('postedStatuses')]
    public function a_relaunch_waiting_for_approval_is_stored_inactive_whatever_status_is_posted(string $owner, int|string|null $status): void
    {
        $actor = $this->actor(owner: $owner);
        $payload = $this->relaunchPayload(source: $actor['source']);

        if ($status !== null) {
            $payload['status'] = $status;
        }

        $response = $this->relaunch(actor: $actor, payload: $payload)->assertOk();

        $response->assertJsonPath('content.data.status', ProductStatus::INACTIVE)
            ->assertJsonPath('content.data.approval_status', ApprovalStatus::PENDING);

        $clone = AuctionProduct::query()->findOrFail($response->json('content.data.id'));
        $this->assertSame(ProductStatus::INACTIVE, (int) $clone->status);
        $this->assertSame(ApprovalStatus::PENDING, $clone->approval_status);
        $this->assertSame(ApprovalStatus::PENDING, $clone->auction_current_status);
    }

    #[Test]
    #[DataProvider('owners')]
    public function an_unknown_status_is_refused_with_a_translated_message(string $owner): void
    {
        $actor = $this->actor(owner: $owner);

        $response = $this->relaunch(actor: $actor, payload: [...$this->relaunchPayload(source: $actor['source']), 'status' => 5]);

        $response->assertStatus(422);
        $this->assertSame(translate('Please select a valid status'), $response->json('errors.0.message'));
        $this->assertSame('status', $response->json('errors.0.error_code'));
    }

    #[Test]
    #[DataProvider('owners')]
    public function a_relaunch_stores_what_the_v6_create_stores_even_with_every_auto_approve_setting_on(string $owner): void
    {
        foreach (['new_product_approval' => 0, 'wholesale_new_product_approval' => 0] as $type => $value) {
            DB::table('business_settings')->updateOrInsert(['type' => $type], ['value' => $value]);
        }
        forgetWebConfig();

        $actor = $this->actor(owner: $owner);

        $created = AuctionProduct::query()->findOrFail(
            $this->post($this->url($actor['base']), $this->createPayload(categoryId: $actor['source']->category_id), $this->headers(actor: $actor))
                ->assertOk()
                ->json('content.data.id')
        );
        $relaunched = AuctionProduct::query()->findOrFail(
            $this->relaunch(actor: $actor, payload: [...$this->relaunchPayload(source: $actor['source']), 'status' => 1])
                ->assertOk()
                ->json('content.data.id')
        );

        $this->assertSame(ApprovalStatus::PENDING, $created->approval_status);
        $this->assertSame(ProductStatus::INACTIVE, (int) $created->status);
        $this->assertSame($created->approval_status, $relaunched->approval_status);
        $this->assertSame((int) $created->status, (int) $relaunched->status);
    }

    #[Test]
    #[DataProvider('owners')]
    public function approving_a_relaunched_auction_makes_it_active(string $owner): void
    {
        $actor = $this->actor(owner: $owner);
        $cloneId = $this->relaunch(actor: $actor, payload: [...$this->relaunchPayload(source: $actor['source']), 'status' => 1])
            ->assertOk()
            ->json('content.data.id');

        $this->actingAs(Admin::query()->where('admin_role_id', 1)->orderBy('id')->firstOrFail(), 'admin')
            ->post(route('admin.auction.products.approve'), ['id' => $cloneId], ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk();

        $clone = AuctionProduct::query()->findOrFail($cloneId);
        $this->assertSame(ProductStatus::ACTIVE, (int) $clone->status);
        $this->assertSame(ApprovalStatus::APPROVED, $clone->approval_status);
        $this->assertSame(AuctionStatus::UPCOMING, $clone->auction_current_status);
    }

    private function actor(string $owner): array
    {
        if ($owner === self::OWNER_SELLER) {
            $seller = $this->seedV6Seller();

            return [
                'base' => 'auction/seller/products',
                'token' => $seller['token'],
                'source' => $this->unsoldAuction(owner: ['owner_type' => OwnerType::SELLER, 'owner_id' => $seller['id'], 'shop_id' => $seller['shop_id']]),
            ];
        }

        $customerId = $this->actingAsApiCustomer();

        return [
            'base' => 'auction/products',
            'token' => null,
            'source' => $this->unsoldAuction(owner: ['owner_type' => OwnerType::CUSTOMER, 'owner_id' => $customerId]),
        ];
    }

    private function relaunch(array $actor, array $payload): TestResponse
    {
        return $this->apiPost("{$actor['base']}/{$actor['source']->id}/relaunch", $payload, $actor['token'] === null ? [] : $this->bearer($actor['token']));
    }

    private function headers(array $actor): array
    {
        return ['Accept' => 'application/json', 'X-localization' => 'en', ...($actor['token'] === null ? [] : $this->bearer($actor['token']))];
    }

    private function relaunchPayload(AuctionProduct $source): array
    {
        return [
            'lang' => ['en'],
            'name' => [$source->getRawOriginal('name')],
            'category_id' => $source->category_id,
            'product_type' => 'physical',
            'item_condition' => ItemCondition::GOOD,
            'entry_fee' => 0,
            'starting_price' => 100,
            'minimum_increment_amount' => 10,
            'maximum_decrement_amount' => 5,
            'shipping_fee' => 0,
            'start_time' => now()->addDay()->format('Y-m-d H:i:s'),
            'end_time' => now()->addDays(3)->format('Y-m-d H:i:s'),
        ];
    }

    private function createPayload(int $categoryId): array
    {
        return [
            'lang' => ['en'],
            'name' => ['Relaunch status listing'],
            'description' => ['Relaunch status listing description'],
            'category_id' => $categoryId,
            'item_condition' => ItemCondition::GOOD,
            'product_type' => 'physical',
            'starting_price' => 100,
            'minimum_increment_amount' => 10,
            'maximum_decrement_amount' => 5,
            'shipping_fee' => 0,
            'auction_start_time' => now()->addDay()->format('Y-m-d H:i:s'),
            'auction_end_time' => now()->addDays(3)->format('Y-m-d H:i:s'),
            'thumbnail' => UploadedFile::fake()->image('thumbnail.png'),
            'images' => [UploadedFile::fake()->image('image.png')],
        ];
    }

    private function unsoldAuction(array $owner): AuctionProduct
    {
        return AuctionProduct::query()->findOrFail($this->seedAuction([
            ...$owner,
            'auction_current_status' => AuctionStatus::UNSOLD,
            'start_time' => now()->subDays(3),
            'end_time' => now()->subDays(2),
        ])->id);
    }
}

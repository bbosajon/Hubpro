<?php

namespace Tests\Feature\Admin\AdvancedSearch;

use App\Enums\BusinessModule;
use App\Models\Admin;
use App\Models\Seller;
use App\Models\User;
use App\Services\BusinessModule\BusinessModuleManager;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Auction\app\Enums\ApprovalStatus;
use Modules\Auction\app\Enums\ItemCondition;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Enums\PaymentStatus;
use Modules\Auction\app\Enums\WithdrawStatus;
use Modules\Auction\app\Models\AuctionCommissionPayment;
use Modules\Auction\app\Models\AuctionParticipant;
use Modules\Auction\app\Models\AuctionProduct;
use Modules\Auction\app\Models\AuctionWithdraw;
use Modules\Auction\app\Services\New\Commission\CommissionService;
use Modules\Auction\app\Services\New\EntryFee\EntryFeeService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\IndexesAdvancedSearchRecords;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\TestCase;

class AuctionRecordSearchTest extends TestCase
{
    use DatabaseTransactions;
    use IndexesAdvancedSearchRecords;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;

    private const PROBE = 'Zqxauctionsearchprobe';

    private const CUSTOMER_FIRST_NAME = 'Zqxbuyerprobe';

    private const CUSTOMER_PHONE = '01799331177';

    private const SUPER_ADMIN_ID = 1;

    private const IN_HOUSE_SELLER_ID = 1;

    private const ENGLISH_SESSION = ['local' => 'en'];

    private const DIGITAL_GATEWAY = 'stripe';

    private const PAYMENT_SECRET = 'zqxcardsecret';

    private const BANK_SECRET = 'zqxbankaccountsecret';

    private const VENDOR_COMMISSION_TYPE = 'commission_payments';

    private const DIGITAL_ENTRY_FEE_TYPE = 'digital_entry_fee_payments';

    private const OFFLINE_ENTRY_FEE_TYPE = 'entry_fee_payments';

    private const CUSTOMER_WITHDRAW_TYPE = 'customer_auction_withdraws';

    private const VENDOR_WITHDRAW_TYPE = 'auction_withdraws';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        config(['search.driver' => 'like']);
        $this->putAuctionSetting(type: 'active_auction_for_vendor', value: 1);
    }

    public function test_a_vendor_finds_its_own_commission_payment_and_never_another_sellers_or_a_customers(): void
    {
        [$owner, $otherVendor] = $this->approvedSellers(count: 2);
        $customer = $this->createCustomer();
        $ownProductId = $this->createAuctionProduct(ownerType: OwnerType::SELLER, ownerId: $owner->id, label: 'own');
        $ownPayment = $this->createCommissionPayment(productId: $ownProductId, ownerType: OwnerType::SELLER, ownerId: $owner->id);
        $foreignPayment = $this->createCommissionPayment(
            productId: $this->createAuctionProduct(ownerType: OwnerType::SELLER, ownerId: $otherVendor->id, label: 'foreign'),
            ownerType: OwnerType::SELLER,
            ownerId: $otherVendor->id,
        );
        $customerPayment = $this->createCommissionPayment(
            productId: $this->createAuctionProduct(ownerType: OwnerType::CUSTOMER, ownerId: $customer->id, label: 'customer'),
            ownerType: OwnerType::CUSTOMER,
            ownerId: $customer->id,
        );

        $uris = $this->urisOfType(response: $this->vendorSearch(seller: $owner), type: self::VENDOR_COMMISSION_TYPE);

        $this->assertSame([$this->relativeRoute(name: 'vendor.auction.reports.transaction-history', parameters: ['search_auction_id' => $ownProductId])], $uris);
        $this->assertSame($owner->id, $this->indexedSellerId(recordType: 'auction_commission_payments', recordId: $ownPayment));
        $this->assertSame($otherVendor->id, $this->indexedSellerId(recordType: 'auction_commission_payments', recordId: $foreignPayment));
        $this->assertNull($this->indexedSellerId(recordType: 'auction_commission_payments', recordId: $customerPayment));
    }

    public function test_admin_finds_a_digital_entry_fee_payment_by_customer_name_and_phone_with_the_digital_link(): void
    {
        $customer = $this->createCustomer();
        $productId = $this->createAuctionProduct(ownerType: OwnerType::ADMIN, ownerId: self::SUPER_ADMIN_ID, label: 'entry');
        $participantId = $this->createDigitalParticipant(productId: $productId, customer: $customer);
        $expectedUri = $this->relativeRoute(name: 'admin.auction.entry-fee-payments', parameters: [
            'auction_id' => $productId,
            'searchValue' => $customer->name,
            'method' => EntryFeeService::LIST_METHOD_DIGITAL,
        ]);

        foreach ([self::CUSTOMER_FIRST_NAME, self::CUSTOMER_PHONE] as $keyword) {
            $response = $this->adminSearch(keyword: $keyword);

            $this->assertSame([$expectedUri], $this->urisOfType(response: $response, type: self::DIGITAL_ENTRY_FEE_TYPE), $keyword);
            $this->assertSame([], $this->urisOfType(response: $response, type: self::OFFLINE_ENTRY_FEE_TYPE), $keyword);
        }

        $this->assertStringContainsString('entry-fee-payments/'.EntryFeeService::LIST_METHOD_DIGITAL, $expectedUri);
        $this->assertNull($this->indexedSellerId(recordType: 'auction_entry_fee_payments', recordId: $participantId));
    }

    public function test_a_participant_is_owned_by_the_vendor_of_its_auction(): void
    {
        [$owner] = $this->approvedSellers(count: 1);
        $participantId = $this->createDigitalParticipant(
            productId: $this->createAuctionProduct(ownerType: OwnerType::SELLER, ownerId: $owner->id, label: 'vendor entry'),
            customer: $this->createCustomer(),
        );

        $this->assertSame($owner->id, $this->indexedSellerId(recordType: 'auction_entry_fee_payments', recordId: $participantId));
    }

    public function test_admin_finds_a_customer_wallet_withdraw_by_the_customers_name(): void
    {
        $customer = $this->createCustomer();
        $withdrawId = $this->createWithdraw(ownerType: OwnerType::CUSTOMER, ownerId: $customer->id);

        $response = $this->adminSearch(keyword: self::CUSTOMER_FIRST_NAME);

        $this->assertSame(
            [$this->relativeRoute(name: 'admin.people.customer.withdraw.show', parameters: ['auctionWithdraw' => $withdrawId])],
            $this->urisOfType(response: $response, type: self::CUSTOMER_WITHDRAW_TYPE),
        );
        $this->assertSame([], $this->urisOfType(response: $response, type: self::VENDOR_WITHDRAW_TYPE));
        $this->assertSame(
            mb_strtolower($customer->f_name.' '.$customer->l_name),
            DB::table('advanced_search_records')->where('record_type', 'auction_withdraws')->where('record_id', $withdrawId)->value('title'),
        );
    }

    public function test_no_withdrawal_or_payment_details_reach_the_search_text(): void
    {
        [$owner] = $this->approvedSellers(count: 1);
        $customer = $this->createCustomer();
        $productId = $this->createAuctionProduct(ownerType: OwnerType::SELLER, ownerId: $owner->id, label: 'private');
        $records = [
            'auction_entry_fee_payments' => $this->createDigitalParticipant(productId: $productId, customer: $customer),
            'auction_withdraws' => $this->createWithdraw(ownerType: OwnerType::CUSTOMER, ownerId: $customer->id),
            'auction_commission_payments' => $this->createCommissionPayment(productId: $productId, ownerType: OwnerType::SELLER, ownerId: $owner->id),
        ];

        foreach ($records as $recordType => $recordId) {
            $searchText = (string) DB::table('advanced_search_records')->where('record_type', $recordType)->where('record_id', $recordId)->value('search_text');

            $this->assertNotSame('', $searchText, $recordType);
            $this->assertStringNotContainsString(self::PAYMENT_SECRET, $searchText, $recordType);
            $this->assertStringNotContainsString(self::BANK_SECRET, $searchText, $recordType);
        }
    }

    public function test_an_employee_without_the_permissions_sees_none_of_the_auction_finance_records(): void
    {
        $customer = $this->createCustomer();
        $this->createDigitalParticipant(
            productId: $this->createAuctionProduct(ownerType: OwnerType::ADMIN, ownerId: self::SUPER_ADMIN_ID, label: 'hidden'),
            customer: $customer,
        );
        $this->createWithdraw(ownerType: OwnerType::CUSTOMER, ownerId: $customer->id);

        $response = $this->adminSearch(keyword: self::CUSTOMER_FIRST_NAME, admin: $this->employeeHolding(permissions: ['retail.dashboard']));

        $this->assertSame([], $this->urisOfType(response: $response, type: self::DIGITAL_ENTRY_FEE_TYPE));
        $this->assertSame([], $this->urisOfType(response: $response, type: self::CUSTOMER_WITHDRAW_TYPE));
    }

    public function test_no_auction_source_is_searched_while_the_auction_module_is_absent(): void
    {
        [$owner] = $this->approvedSellers(count: 1);
        $customer = $this->createCustomer();
        $productId = $this->createAuctionProduct(ownerType: OwnerType::SELLER, ownerId: $owner->id, label: 'absent');
        $this->createCommissionPayment(productId: $productId, ownerType: OwnerType::SELLER, ownerId: $owner->id);
        $this->createDigitalParticipant(productId: $productId, customer: $customer);
        $this->createWithdraw(ownerType: OwnerType::CUSTOMER, ownerId: $customer->id);

        $this->makeAuctionUnavailable();

        $adminTypes = collect($this->adminSearch(keyword: self::CUSTOMER_FIRST_NAME)->json('result'))->keys()->all();
        $vendorTypes = collect($this->vendorSearch(seller: $owner, businessModule: BusinessModule::RETAIL)->json('result'))->keys()->all();

        $this->assertNotContains(self::DIGITAL_ENTRY_FEE_TYPE, $adminTypes);
        $this->assertNotContains(self::CUSTOMER_WITHDRAW_TYPE, $adminTypes);
        $this->assertNotContains(self::VENDOR_COMMISSION_TYPE, $vendorTypes);
    }

    private function adminSearch(string $keyword, ?Admin $admin = null): TestResponse
    {
        return $this->actingAs($admin ?? $this->superAdmin(), 'admin')
            ->withSession(self::ENGLISH_SESSION)
            ->getJson(route('admin.v2.advanced-search', ['keyword' => $keyword, 'business_module' => BusinessModule::AUCTION]))
            ->assertOk();
    }

    private function vendorSearch(Seller $seller, string $businessModule = BusinessModule::AUCTION): TestResponse
    {
        return $this->actingAs($seller, 'seller')
            ->withSession(self::ENGLISH_SESSION)
            ->getJson(route('vendor.advanced-search', ['keyword' => self::PROBE, 'business_module' => $businessModule]))
            ->assertOk();
    }

    private function urisOfType(TestResponse $response, string $type): array
    {
        return collect($response->json('result.'.$type) ?? [])->pluck('uri')->values()->all();
    }

    private function relativeRoute(string $name, array $parameters = []): string
    {
        return ltrim(route($name, $parameters, false), '/');
    }

    private function indexedSellerId(string $recordType, int $recordId): ?int
    {
        $sellerId = DB::table('advanced_search_records')->where('record_type', $recordType)->where('record_id', $recordId)->value('seller_id');

        return $sellerId === null ? null : (int) $sellerId;
    }

    private function makeAuctionUnavailable(): void
    {
        $this->app->instance(BusinessModuleManager::class, new class([BusinessModule::AUCTION]) extends BusinessModuleManager
        {
            public function __construct(private readonly array $unavailableKeys) {}

            public function isInstalled(string $key): bool
            {
                return ! in_array($key, $this->unavailableKeys, true) && parent::isInstalled($key);
            }
        });

        foreach (['admin.v2.advanced-search', 'vendor.advanced-search'] as $routeName) {
            app('router')->getRoutes()->getByName($routeName)->controller = null;
        }
    }

    private function superAdmin(): Admin
    {
        return $this->requireFixture(Admin::query()->find(self::SUPER_ADMIN_ID), 'super admin');
    }

    private function employeeHolding(array $permissions): Admin
    {
        $roleId = DB::table('admin_roles')->insertGetId([
            'name' => 'Auction search probe role',
            'module_access' => json_encode($permissions),
            'status' => 1,
        ]);

        $employeeId = DB::table('admins')->insertGetId([
            'name' => 'Auction search probe employee',
            'email' => 'auction-search-probe-'.Str::lower(Str::random(8)).'@example.test',
            'password' => bcrypt('auction-search-probe'),
            'admin_role_id' => $roleId,
            'status' => 1,
        ]);

        return Admin::query()->findOrFail($employeeId)->load('role');
    }

    private function approvedSellers(int $count): array
    {
        $sellers = Seller::query()
            ->where('status', 'approved')
            ->where('id', '!=', self::IN_HOUSE_SELLER_ID)
            ->whereHas('shops', fn ($shops) => $shops->where('author_type', 'vendor'))
            ->orderBy('id')
            ->limit($count)
            ->get()
            ->all();

        if (count($sellers) < $count) {
            $this->markTestSkipped('Test database has fewer than '.$count.' approved sellers with a vendor shop.');
        }

        return $sellers;
    }

    private function createCustomer(): User
    {
        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'name' => self::CUSTOMER_FIRST_NAME.' Customer',
            'f_name' => self::CUSTOMER_FIRST_NAME,
            'l_name' => 'Customer',
            'email' => 'auction-search-'.Str::lower(Str::random(8)).'@example.test',
            'phone' => self::CUSTOMER_PHONE,
            'password' => bcrypt('password'),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    private function createAuctionProduct(string $ownerType, int $ownerId, string $label): int
    {
        $productId = DB::table('auction_products')->insertGetId([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'name' => self::PROBE.' '.$label,
            'slug' => Str::slug(self::PROBE.'-'.$label).'-'.uniqid(),
            'item_condition' => ItemCondition::NEW,
            'approval_status' => ApprovalStatus::APPROVED,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->indexAdvancedSearchRecord(modelClass: AuctionProduct::class, id: $productId);

        return $productId;
    }

    private function createCommissionPayment(int $productId, string $ownerType, int $ownerId): int
    {
        $paymentId = DB::table('auction_commission_payments')->insertGetId([
            'auction_product_id' => $productId,
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'amount' => 12,
            'payment_method' => CommissionService::METHOD_WALLET,
            'payment_info' => json_encode(['account' => self::BANK_SECRET, 'card' => self::PAYMENT_SECRET]),
            'payment_status' => PaymentStatus::PAID,
            'transaction_ref' => 'ZQXCOM'.Str::upper(Str::random(6)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->indexAdvancedSearchRecord(modelClass: AuctionCommissionPayment::class, id: $paymentId);

        return $paymentId;
    }

    private function createDigitalParticipant(int $productId, User $customer): int
    {
        $transactionId = DB::table('auction_transactions')->insertGetId([
            'transaction_id' => (string) Str::uuid(),
            'auction_product_id' => $productId,
            'user_id' => $customer->id,
            'type' => EntryFeeService::TRANSACTION_TYPE_ENTRY_FEE,
            'amount' => 5,
            'payment_method' => self::DIGITAL_GATEWAY,
            'payment_info' => json_encode(['card' => self::PAYMENT_SECRET]),
            'payment_status' => PaymentStatus::PAID,
            'transaction_ref' => 'ZQXREF'.Str::upper(Str::random(6)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $participantId = DB::table('auction_participants')->insertGetId([
            'auction_product_id' => $productId,
            'user_id' => $customer->id,
            'entry_fee_paid_status' => PaymentStatus::PAID,
            'entry_fee_paid_amount' => 5,
            'entry_fee_payment_method' => self::DIGITAL_GATEWAY,
            'entry_fee_payment_status' => PaymentStatus::VERIFIED,
            'transaction_id' => $transactionId,
            'joined_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->indexAdvancedSearchRecord(modelClass: AuctionParticipant::class, id: $participantId);

        return $participantId;
    }

    private function createWithdraw(string $ownerType, int $ownerId): int
    {
        $withdrawId = DB::table('auction_withdraws')->insertGetId([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'auction_product_id' => null,
            'amount' => 20,
            'withdrawal_method_fields' => json_encode(['account_number' => self::BANK_SECRET]),
            'request_time' => now(),
            'status' => WithdrawStatus::PENDING,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->indexAdvancedSearchRecord(modelClass: AuctionWithdraw::class, id: $withdrawId);

        return $withdrawId;
    }
}

<?php

namespace Tests\Feature\Security;

use App\Enums\VendorStatus;
use App\Models\Admin;
use App\Models\DeliveryMan;
use App\Models\Seller;
use App\Services\New\Auth\VendorAuthService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorAccountStatusApiAccessTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const V6_PROFILE_URI = 'api/v6/seller/profile';

    private const V6_COURIER_CONFIG_URI = 'api/v6/seller/courier/config';

    private const LEGACY_URIS = [
        'ai' => 'api/v3/seller/product/generate-limit-check',
        'tax' => 'api/v3/seller/get-vat-tax-report-list',
        'courier' => 'api/v3/seller/courier/track/1',
    ];

    private const LEGACY_UNAUTHORISED_KEY = 'auth-001';

    private Seller $seller;

    private VendorAuthService $vendorAuthService;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->vendorAuthService = app(VendorAuthService::class);
        $this->seller = $this->requireFixture(
            Seller::query()->whereHas('shop')->where('status', VendorStatus::APPROVED)->orderBy('id')->first(),
            'approved vendor with a shop',
        );
    }

    public static function blockedStatuses(): array
    {
        return [
            'pending' => [VendorStatus::PENDING, 'vendor_approval_pending_403'],
            'suspended' => [VendorStatus::SUSPENDED, 'vendor_approval_revoked_403'],
            'rejected' => [VendorStatus::REJECTED, 'vendor_approval_revoked_403'],
        ];
    }

    public static function adminDecisionsAwayFromApproved(): array
    {
        return [
            'suspended' => [VendorStatus::SUSPENDED],
            'rejected' => [VendorStatus::REJECTED],
        ];
    }

    public function test_an_approved_vendor_reaches_v6_and_every_legacy_module_endpoint(): void
    {
        $token = $this->tokenForStatus(status: VendorStatus::APPROVED);

        $this->bearerGet(self::V6_PROFILE_URI, $token)->assertOk();
        $this->assertNotRefusedForStatus($this->bearerGet(self::V6_COURIER_CONFIG_URI, $token));

        foreach (self::LEGACY_URIS as $module => $uri) {
            $response = $this->bearerGet($uri, $token);

            $this->assertNotSame(401, $response->getStatusCode(), $module.' refused an approved vendor');
            $this->assertArrayNotHasKey(self::LEGACY_UNAUTHORISED_KEY, $response->json() ?? [], $module);
        }
    }

    #[DataProvider('blockedStatuses')]
    public function test_a_vendor_who_is_not_approved_is_refused_by_v6_endpoints(string $status, string $identicalCode): void
    {
        $token = $this->tokenForStatus(status: $status);

        $this->bearerGet(self::V6_PROFILE_URI, $token)
            ->assertForbidden()
            ->assertJsonPath('identical_code', $identicalCode);

        $this->bearerGet(self::V6_COURIER_CONFIG_URI, $token)
            ->assertForbidden()
            ->assertJsonPath('identical_code', $identicalCode);
    }

    #[DataProvider('blockedStatuses')]
    public function test_a_vendor_who_is_not_approved_is_refused_by_the_legacy_ai_tax_and_courier_endpoints(string $status): void
    {
        $token = $this->tokenForStatus(status: $status);

        foreach (self::LEGACY_URIS as $module => $uri) {
            $this->bearerGet($uri, $token)
                ->assertStatus(401)
                ->assertExactJson([self::LEGACY_UNAUTHORISED_KEY => translate('Your existing session token does not authorize you anymore')]);
        }
    }

    #[DataProvider('adminDecisionsAwayFromApproved')]
    public function test_an_admin_status_change_away_from_approved_revokes_the_vendor_and_delivery_man_tokens(string $status): void
    {
        $admin = $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
        $token = $this->tokenForStatus(status: VendorStatus::APPROVED);
        $deliveryManId = DB::table('delivery_men')->insertGetId([
            'seller_id' => $this->seller->id,
            'f_name' => 'Status',
            'l_name' => 'Rider',
            'phone' => '+8801'.random_int(100000000, 999999999),
            'password' => bcrypt('Secret#123'),
            'auth_token' => hash('sha256', 'rider-token-'.$status),
            'is_active' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->post(route('admin.people.vendors.update-status'), ['id' => $this->seller->id, 'status' => $status])
            ->assertRedirect();

        $this->assertSame($status, DB::table('sellers')->where('id', $this->seller->id)->value('status'));
        $this->assertNull(DB::table('sellers')->where('id', $this->seller->id)->value('auth_token'));
        $this->assertNull(DeliveryMan::query()->whereKey($deliveryManId)->value('auth_token'));

        DB::table('sellers')->where('id', $this->seller->id)->update(['status' => VendorStatus::APPROVED]);

        $this->bearerGet(self::V6_PROFILE_URI, $token)->assertStatus(401);
        $this->bearerGet(self::LEGACY_URIS['ai'], $token)->assertStatus(401);
    }

    private function tokenForStatus(string $status): string
    {
        DB::table('sellers')->where('id', $this->seller->id)->update(['status' => $status]);

        return $this->vendorAuthService->issueAccessToken(account: $this->seller);
    }

    private function assertNotRefusedForStatus(TestResponse $response): void
    {
        $this->assertNotSame(401, $response->getStatusCode());
        $this->assertNotContains($response->json('identical_code'), ['vendor_approval_pending_403', 'vendor_approval_revoked_403']);
    }

    private function bearerGet(string $uri, string $token): TestResponse
    {
        return $this->getJson($uri, ['Authorization' => 'Bearer '.$token, 'lang' => 'en']);
    }
}

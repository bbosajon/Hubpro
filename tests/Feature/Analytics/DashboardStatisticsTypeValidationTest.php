<?php

namespace Tests\Feature\Analytics;

use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Seller;
use App\Services\New\AdminRoleService;
use App\Services\New\OrderTransactionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DashboardStatisticsTypeValidationTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    private function actAsMasterAdmin(): void
    {
        $admin = new Admin(['admin_role_id' => AdminRoleService::SUPER_ADMIN_ROLE_ID, 'status' => 1]);
        $admin->id = 1;
        $admin->setRelation('role', new AdminRole(['status' => 1, 'module_access' => json_encode([])]));

        $this->actingAs($admin, 'admin');
    }

    public static function adminRoutes(): array
    {
        return [
            'retail order statistics' => ['admin/retail/dashboard/order-statistics'],
            'retail earning statistics' => ['admin/retail/dashboard/earning-statistics'],
            'wholesale order statistics' => ['admin/wholesale/dashboard/order-statistics'],
            'wholesale earning statistics' => ['admin/wholesale/dashboard/earning-statistics'],
        ];
    }

    public static function vendorRoutes(): array
    {
        return [
            'retail earning statistics' => ['vendor/retail/dashboard/earning-statistics'],
            'wholesale order statistics' => ['vendor/wholesale/dashboard/order-statistics'],
            'wholesale earning statistics' => ['vendor/wholesale/dashboard/earning-statistics'],
        ];
    }

    #[DataProvider('adminRoutes')]
    public function test_an_unknown_admin_statistics_period_is_refused_with_422(string $uri): void
    {
        $this->actAsMasterAdmin();

        $this->withSession(['local' => 'en'])
            ->getJson($uri.'?type=bogus')
            ->assertStatus(422)
            ->assertJsonPath('errors.0.error_code', 'type')
            ->assertJsonPath('errors.0.message', 'Choose a valid statistics period');
        $this->getJson($uri.'?type='.OrderTransactionService::STATISTICS_MONTH)->assertOk()->assertJsonStructure(['view']);
    }

    #[DataProvider('vendorRoutes')]
    public function test_an_unknown_vendor_statistics_period_is_refused_with_422(string $uri): void
    {
        $seller = $this->requireFixture(
            Seller::query()->where('status', 'approved')->whereHas('shops')->orderBy('id')->first(),
            'approved seller with a shop',
        );
        $this->actingAs($seller, 'seller');

        $this->getJson($uri.'?type=bogus')->assertStatus(422)->assertJsonPath('errors.0.error_code', 'type');
        $this->getJson($uri.'?type='.OrderTransactionService::STATISTICS_WEEK)->assertOk()->assertJsonStructure(['view']);
    }
}

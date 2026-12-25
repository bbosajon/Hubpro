<?php

namespace Tests\Feature\Security;

use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class CatalogueModerationRouteGuardTest extends TestCase
{
    use DatabaseTransactions;

    private const ROLE_ID = 900921;

    private const EMPLOYEE_ID = 900922;

    public static function routes(): array
    {
        return [
            'retail approve' => ['admin/retail/products/approve-status', 'product', 'retail'],
            'retail sub category delete' => ['admin/retail/sub-category/delete', 'sub_category', 'retail'],
            'retail sub sub category delete' => ['admin/retail/sub-sub-category/delete', 'sub_sub_category', 'retail'],
            'retail brand delete' => ['admin/retail/brand/delete', 'brand', 'retail'],
            'retail attribute delete' => ['admin/retail/attribute/delete', 'attribute', 'retail'],
            'wholesale approve' => ['admin/wholesale/products/vendor/approve', 'product', 'wholesale'],
            'wholesale sub category delete' => ['admin/wholesale/sub-category/delete', 'sub_category', 'wholesale'],
            'wholesale sub sub category delete' => ['admin/wholesale/sub-sub-category/delete', 'sub_sub_category', 'wholesale'],
            'wholesale brand delete' => ['admin/wholesale/brand/delete', 'brand', 'wholesale'],
            'wholesale attribute delete' => ['admin/wholesale/attribute/delete', 'attribute', 'wholesale'],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (str_ends_with(DB::connection()->getDatabaseName(), '_snapshot_test')) {
            $this->markTestSkipped('Refusing to write fixtures into the API snapshot clone.');
        }
    }

    #[Test]
    #[DataProvider('routes')]
    public function a_guest_is_refused(string $uri, string $fixture, string $businessModule): void
    {
        [$table, $id, $column, $expected] = $this->fixture(type: $fixture, businessModule: $businessModule);

        $response = $this->post($uri, ['id' => $id]);

        $response->assertNotFound();
        $this->assertSame($expected, DB::table($table)->where('id', $id)->value($column));
    }

    #[Test]
    #[DataProvider('routes')]
    public function an_employee_without_the_catalogue_module_is_refused(string $uri, string $fixture, string $businessModule): void
    {
        [$table, $id, $column, $expected] = $this->fixture(type: $fixture, businessModule: $businessModule);

        $this->actingAs($this->employeeHolding(permissions: []), 'admin')
            ->post($uri, ['id' => $id])
            ->assertForbidden();

        $this->assertSame($expected, DB::table($table)->where('id', $id)->value($column));
    }

    private function fixture(string $type, string $businessModule): array
    {
        return match ($type) {
            'product' => $this->pendingProduct(businessModule: $businessModule),
            'sub_category' => ['categories', $this->insertCategory(businessModule: $businessModule, position: 1), 'position', 1],
            'sub_sub_category' => ['categories', $this->insertCategory(businessModule: $businessModule, position: 2), 'position', 2],
            'brand' => ['brands', $this->insertBrand(businessModule: $businessModule), 'status', 1],
            'attribute' => ['attributes', $this->insertAttribute(businessModule: $businessModule), 'business_module', $businessModule],
        };
    }

    private function pendingProduct(string $businessModule): array
    {
        $productId = DB::table('products')->where('business_module', $businessModule)->value('id');

        if ($productId === null) {
            return ['products', PHP_INT_MAX, 'request_status', null];
        }

        DB::table('products')->where('id', $productId)->update(['request_status' => 0]);

        return ['products', (int) $productId, 'request_status', 0];
    }

    private function insertCategory(string $businessModule, int $position): int
    {
        $parentId = 0;

        for ($level = 0; $level < $position; $level++) {
            $parentId = $this->insertCategoryRow(businessModule: $businessModule, position: $level, parentId: $parentId);
        }

        return $this->insertCategoryRow(businessModule: $businessModule, position: $position, parentId: $parentId);
    }

    private function insertCategoryRow(string $businessModule, int $position, int $parentId): int
    {
        return (int) DB::table('categories')->insertGetId([
            'business_module' => $businessModule,
            'name' => 'Guarded category '.Str::random(6),
            'slug' => 'guarded-category-'.Str::lower(Str::random(8)),
            'parent_id' => $parentId,
            'position' => $position,
            'home_status' => 1,
            'priority' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertBrand(string $businessModule): int
    {
        return (int) DB::table('brands')->insertGetId([
            'business_module' => $businessModule,
            'name' => 'Guarded brand '.Str::random(6),
            'slug' => 'guarded-brand-'.Str::lower(Str::random(8)),
            'image' => 'def.png',
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertAttribute(string $businessModule): int
    {
        return (int) DB::table('attributes')->insertGetId([
            'business_module' => $businessModule,
            'name' => 'Guarded attribute '.Str::random(6),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function employeeHolding(array $permissions): Admin
    {
        DB::table('admin_roles')->updateOrInsert(
            ['id' => self::ROLE_ID],
            ['name' => 'Catalogue guard fixture', 'status' => 1, 'module_access' => json_encode(array_values($permissions))]
        );

        DB::table('admins')->updateOrInsert(
            ['id' => self::EMPLOYEE_ID],
            [
                'name' => 'Catalogue guard employee',
                'email' => 'catalogue-guard@example.test',
                'password' => bcrypt('catalogue-guard'),
                'admin_role_id' => self::ROLE_ID,
                'status' => 1,
            ]
        );

        return Admin::query()->findOrFail(self::EMPLOYEE_ID)->load('role');
    }
}

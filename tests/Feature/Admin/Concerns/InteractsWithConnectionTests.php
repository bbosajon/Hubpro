<?php

namespace Tests\Feature\Admin\Concerns;

use App\Models\Admin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;

trait InteractsWithConnectionTests
{
    private const CONNECTION_TEST_MASTER_ADMIN_ID = 1;

    private const CONNECTION_TEST_ROLE_ID = 900921;

    private const CONNECTION_TEST_EMPLOYEE_ID = 900922;

    private const CONNECTION_TEST_STUB_VIEW_ROOT = __DIR__.'/../../../../storage/framework/testing/connection-test-views';

    private const CONNECTION_TEST_STUB_LAYOUT = 'layouts/admin/app';

    protected function tearDown(): void
    {
        $layout = self::CONNECTION_TEST_STUB_VIEW_ROOT.'/'.self::CONNECTION_TEST_STUB_LAYOUT.'.blade.php';

        if (is_file($layout)) {
            unlink($layout);
        }

        parent::tearDown();
    }

    private function postTest(string $route, array $input, array $parameters = []): TestResponse
    {
        return $this->actingAs($this->masterAdmin(), 'admin')
            ->withSession(['local' => 'en'])
            ->postJson(route($route, $parameters), $input);
    }

    private function masterAdmin(): Admin
    {
        DB::table('admins')->insertOrIgnore([
            'id' => self::CONNECTION_TEST_MASTER_ADMIN_ID,
            'name' => 'Connection test master admin',
            'email' => 'connection-test-master@example.test',
            'password' => bcrypt('connection-test-master'),
            'admin_role_id' => 1,
            'status' => 1,
        ]);

        return Admin::query()->findOrFail(self::CONNECTION_TEST_MASTER_ADMIN_ID);
    }

    private function employeeHolding(array $permissions): Admin
    {
        DB::table('admin_roles')->updateOrInsert(
            ['id' => self::CONNECTION_TEST_ROLE_ID],
            ['name' => 'Connection test fixture', 'status' => 1, 'module_access' => json_encode($permissions)]
        );
        DB::table('admins')->updateOrInsert(
            ['id' => self::CONNECTION_TEST_EMPLOYEE_ID],
            [
                'name' => 'Connection test employee',
                'email' => 'connection-test-employee@example.test',
                'password' => bcrypt('connection-test-employee'),
                'admin_role_id' => self::CONNECTION_TEST_ROLE_ID,
                'status' => 1,
            ]
        );

        return Admin::query()->findOrFail(self::CONNECTION_TEST_EMPLOYEE_ID)->load('role');
    }

    private function assertEveryRouteRefusesAnEmployeeWithoutThePermission(array $routes): void
    {
        $employee = $this->employeeHolding(permissions: ['retail.dashboard']);

        foreach ($routes as $route => $parameters) {
            $response = $this->actingAs($employee, 'admin')->withSession(['local' => 'en'])->postJson(route($route, $parameters), []);

            $this->assertTrue(
                $response->isRedirection() || $response->getStatusCode() === 403,
                "{$route} was not refused, status ".$response->getStatusCode(),
            );
        }
    }

    private function stubAdminLayout(): void
    {
        $path = self::CONNECTION_TEST_STUB_VIEW_ROOT.'/'.self::CONNECTION_TEST_STUB_LAYOUT.'.blade.php';

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, "@yield('content')@stack('script')");
        View::getFinder()->prependLocation(self::CONNECTION_TEST_STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }
}

<?php

namespace Tests\Feature\Settings;

use App\Services\New\DatabaseTableService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabaseTableServiceTest extends TestCase
{
    public function test_summaries_and_deletable_tables_leave_out_views_and_unknown_names(): void
    {
        $views = DB::table('information_schema.tables')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_type', 'VIEW')
            ->pluck('TABLE_NAME')
            ->all();

        if ($views === []) {
            $this->markTestSkipped('The test database has no views.');
        }

        $service = app(DatabaseTableService::class);
        $summaryNames = array_column($service->getTableSummaries(), 'name');

        $this->assertSame([], array_values(array_intersect($views, $summaryNames)));
        $this->assertContains('orders', $summaryNames);
        $this->assertSame(['orders'], $service->getDeletableTables(tables: [...$views, 'orders', 'not_a_table']));
    }
}

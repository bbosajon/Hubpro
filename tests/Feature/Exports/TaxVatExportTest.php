<?php

namespace Tests\Feature\Exports;

use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Modules\TaxModule\app\Exports\Queued\Exports;
use Modules\TaxModule\app\Http\Controllers\TaxVatController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class TaxVatExportTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Storage::fake('local');
        config(['exports.disk' => 'local']);
    }

    public function test_inline_download_keeps_the_original_file_name(): void
    {
        Excel::fake();
        Queue::fake();

        $this->callExport(type: 'csv');
        $this->callExport(type: 'xlsx');

        Excel::assertDownloaded('TaxList.csv');
        Excel::assertDownloaded('TaxList.xlsx');
    }

    public function test_export_above_the_old_queue_threshold_still_downloads_inline(): void
    {
        Excel::fake();
        Queue::fake();
        config(['exports.queue_threshold' => -1]);

        $response = $this->callExport(type: 'xlsx', businessModule: 'wholesale');

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        Excel::assertDownloaded('TaxList.xlsx');
        $this->assertDatabaseMissing('report_exports', ['report' => Exports::REPORT_PREFIX.'wholesale']);
        Queue::assertNothingPushed();
    }

    public function test_every_business_module_has_its_own_report(): void
    {
        $this->assertSame(
            ['vat-tax-list-retail', 'vat-tax-list-wholesale', 'vat-tax-list-auction'],
            array_keys((new Exports)->reports()),
        );
    }

    private function actingAdmin(): void
    {
        $this->actingAs($this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin'), 'admin');
    }

    private function callExport(string $type, string $businessModule = 'retail'): mixed
    {
        $this->actingAdmin();

        return app(TaxVatController::class)->export(Request::create('/', 'GET', [
            'type' => $type,
            'business_module' => $businessModule,
        ]));
    }
}

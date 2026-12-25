<?php

namespace App\Http\Controllers\Admin\Settings;

use App\Http\Controllers\BaseController;
use App\Services\New\DatabaseTableService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Exception;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class DatabaseSettingController extends BaseController
{
    public function __construct(private readonly DatabaseTableService $databaseTableService) {}

    public function index(?Request $request, ?string $type = null): View
    {
        $tables = $this->databaseTableService->getTableSummaries();

        return view('admin-views.business-settings.db-index', compact('tables'));
    }

    public function delete(Request $request): RedirectResponse
    {
        if (config('app.mode') == 'demo') {
            ToastMagic::error(translate('Uploading ZIP files is currently unavailable in demo mode'));

            return back();
        }

        $tables = $this->databaseTableService->getDeletableTables(tables: (array) $request['tables']);

        if (count($tables) == 0) {
            ToastMagic::error(translate('No Table Updated'));

            return back();
        }

        try {
            $this->databaseTableService->deleteTableRows(tables: $tables);
        } catch (Exception $exception) {
            ToastMagic::error(translate('Failed to update'));

            return back();
        }

        ToastMagic::success(translate('Updated successfully'));

        return back();
    }
}

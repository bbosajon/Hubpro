<?php

namespace App\Http\Controllers\Admin\Report;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Report\LedgerOutbox\FilterRequest;
use App\Services\New\Ledger\LedgerOutboxService;
use Illuminate\Contracts\View\View;

class LedgerOutboxController extends Controller
{
    public function __construct(private readonly LedgerOutboxService $ledgerOutboxService) {}

    public function index(FilterRequest $request): View
    {
        return view('admin-views.transaction.ledger-outbox', [
            'stuckEntries' => $this->ledgerOutboxService->getList(
                searchValue: $request->validated('searchValue'),
                dataLimit: getWebConfig(name: 'pagination_limit'),
                page: $request->validated('page') ? (int) $request->validated('page') : null,
                filters: [LedgerOutboxService::FILTER_STUCK => true],
            ),
            'searchValue' => $request->validated('searchValue'),
            'stuckAttempts' => LedgerOutboxService::STUCK_ATTEMPTS,
        ]);
    }
}

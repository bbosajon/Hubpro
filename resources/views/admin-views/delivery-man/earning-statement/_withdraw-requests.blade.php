<div class="card mt-3">
    <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-3">
        <h4 class="mb-0 d-flex align-items-center gap-2">
            <i class="fi fi-rr-money-check-edit text-primary"></i>
            {{ translate('Withdraw Request') }}
            <span class="badge badge-soft-info">{{ $withdrawRequests->total() }}</span>
        </h4>
        <ul class="nav nav-pills nav--tab gap-2 mb-0">
            @foreach ([
                'all' => translate('All Request'),
                'pending' => translate('Pending'),
                'approved' => translate('Approved'),
                'denied' => translate('Denied'),
            ] as $status => $statusLabel)
                <li class="nav-item">
                    <a class="nav-link py-2 {{ $withdrawStatus === $status ? 'active' : '' }}"
                       href="{{ route('admin.people.delivery-man.earning-statement-overview', ['id' => $deliveryMan->id, 'withdraw_status' => $status]) }}">
                        {{ $statusLabel }}
                        <span>({{ $status === 'all' ? array_sum($withdrawStatusCounts) : $withdrawStatusCounts[$status] }})</span>
                    </a>
                </li>
            @endforeach
        </ul>
    </div>
    <div class="card-body p-0">
        @include('admin-views.delivery-man.earning-statement._withdraw-table')
    </div>
    @if ($withdrawRequests->hasPages())
        <div class="card-footer d-flex justify-content-center justify-content-md-end">
            {{ $withdrawRequests->links() }}
        </div>
    @endif
</div>

<div class="offcanvas offcanvas-end" tabindex="-1" id="offcanvasWithdraw" aria-labelledby="offcanvasWithdrawLabel">
    <div class="offcanvas-header bg-section">
        <h3 class="mb-0">{{ translate('Withdraw information') }}</h3>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="{{ translate('Close') }}"></button>
    </div>
    <div class="offcanvas-body">
        <div class="card">
            <div class="card-body">
                <div class="withdraw-info-sidebar-wrap withdraw-details-view"></div>
            </div>
        </div>
    </div>
</div>

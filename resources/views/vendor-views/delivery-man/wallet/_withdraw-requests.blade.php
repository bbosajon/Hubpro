<div class="card mt-3">
    <div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-3">
        <h4 class="mb-0 d-flex align-items-center gap-2">
            <i class="fi fi-rr-money-check-edit text-primary"></i>
            {{ translate('Withdraw Request') }}
            <span class="badge badge-soft-info">{{ $withdrawRequests->total() }}</span>
        </h4>
        <div class="inline-page-menu">
            <ul class="list-unstyled flex-wrap d-flex gap-2 mb-0">
                @foreach ([
                    'all' => translate('All Request'),
                    'pending' => translate('Pending'),
                    'approved' => translate('Approved'),
                    'denied' => translate('Denied'),
                ] as $status => $statusLabel)
                    <li class="{{ $withdrawStatus === $status ? 'active' : '' }}">
                        <a href="{{ route('vendor.delivery-man.wallet.index', ['id' => $deliveryMan->id, 'withdraw_status' => $status]) }}">
                            {{ $statusLabel }}
                            <span>({{ $status === 'all' ? array_sum($withdrawStatusCounts) : $withdrawStatusCounts[$status] }})</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>
    </div>
    <div class="card-body p-0">
        @include('vendor-views.delivery-man.wallet._withdraw-table')
    </div>
    @if ($withdrawRequests->hasPages())
        <div class="card-footer d-flex justify-content-center justify-content-md-end">
            {{ $withdrawRequests->links() }}
        </div>
    @endif
</div>
<div class="withdraw-info-sidebar-wrap withdraw-details-view"></div>

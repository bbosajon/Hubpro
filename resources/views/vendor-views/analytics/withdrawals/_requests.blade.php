<div class="bo-panel bo-details bo-vendor-withdrawals__table">
    <div class="bo-panel__head">
        <div>
            <h3 class="bo-panel__title">{{ translate('Withdrawal requests') }}</h3>
            <div class="bo-bar__meta">{{ (isSingularCount(number_format($requests->total())) ? translate(':count record', ['count' => number_format($requests->total())]) : translate(':count records', ['count' => number_format($requests->total())])) }}</div>
        </div>
        <div class="d-flex gap-2">
            <form method="GET" action="{{ $filterUrl }}" class="bo-search">
                @foreach(request()->except(['search', 'page']) as $key => $value)
                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                @endforeach
                <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="{{ translate('Search requests') }}" aria-label="{{ translate('Search by request ID') }}">
            </form>
            <a href="{{ $exportUrl }}" class="btn bo-btn-outline"><i class="fi fi-rr-download"></i> {{ translate('Export') }}</a>
        </div>
    </div>
    @if(count($requestRows))
        <div class="bo-table-wrap">
            <table class="bo-table">
                <thead>
                <tr>
                    <th>{{ translate('Request ID') }}</th>
                    <th>{{ translate('Requested on') }}</th>
                    <th>{{ translate('Method') }}</th>
                    <th class="text-end">{{ translate('Amount') }}</th>
                    <th>{{ translate('Updated on') }}</th>
                    <th>{{ translate('Admin note') }}</th>
                    <th>{{ translate('Status') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach($requestRows as $row)
                    <tr>
                        <td class="bo-vendor-withdrawals__id">{{ $row['id'] }}</td>
                        <td>{{ $row['requested_on'] }}</td>
                        <td>{{ $row['method'] }}</td>
                        <td class="text-end font-weight-bold">{{ $row['amount'] }}</td>
                        <td>{{ $row['updated_on'] }}</td>
                        <td>{{ $row['note'] }}</td>
                        <td><span class="bo-status__pill bo-status-pill--{{ $row['status'][0] }}">{{ $row['status'][1] }}</span></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="bo-table-footer">
            <span>{{ (isSingularCount($requests->total()) ? translate(':from–:to of :total record', ['from' => $requests->firstItem(), 'to' => $requests->lastItem(), 'total' => $requests->total()]) : translate(':from–:to of :total records', ['from' => $requests->firstItem(), 'to' => $requests->lastItem(), 'total' => $requests->total()])) }}</span>
            {{ $requests->links() }}
        </div>
    @else
        @include('admin-views.analytics.partials._empty-list', ['message' => translate('No payout requests in this period')])
    @endif
</div>

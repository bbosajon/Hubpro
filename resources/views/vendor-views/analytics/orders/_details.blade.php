<div class="bo-panel bo-details">
    <div class="bo-panel__head">
        <div>
            <div class="bo-section-label mb-1">{{ translate('Order details') }}</div>
            <div class="bo-section-caption mb-0 mt-0">{{ (isSingularCount(number_format($orders->total())) ? translate(':count order', ['count' => number_format($orders->total())]) : translate(':count orders', ['count' => number_format($orders->total())])) }}</div>
        </div>
        <div class="d-flex gap-2">
            <form method="GET" action="{{ route('vendor.analytics.orders') }}" class="bo-search">
                @foreach(request()->except(['search', 'page']) as $key => $value)
                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                @endforeach
                <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="{{ translate('Search orders') }}" aria-label="{{ translate('Search orders') }}">
            </form>
            <a href="{{ route('vendor.analytics.orders.export', request()->except(['page'])) }}" class="btn bo-btn-outline"><i class="fi fi-rr-download"></i> {{ translate('Export') }}</a>
        </div>
    </div>
    @if(count($orderRows))
        <div class="bo-table-wrap">
            <table class="bo-table">
                <thead>
                <tr>
                    <th>@include('admin-views.analytics.partials._sort-link', ['link' => $sortLinks['id'], 'label' => translate('Order ID')])</th>
                    <th>@include('admin-views.analytics.partials._sort-link', ['link' => $sortLinks['date'], 'label' => translate('Date')])</th>
                    <th>{{ translate('Customer') }}</th>
                    <th>{{ translate('Module') }}</th>
                    <th>{{ translate('Payment') }}</th>
                    <th>{{ translate('Delivered by') }}</th>
                    <th class="text-end">@include('admin-views.analytics.partials._sort-link', ['link' => $sortLinks['amount'], 'label' => translate('Amount')])</th>
                    <th>@include('admin-views.analytics.partials._sort-link', ['link' => $sortLinks['status'], 'label' => translate('Status')])</th>
                </tr>
                </thead>
                <tbody>
                @foreach($orderRows as $row)
                    <tr>
                        <td>
                            @if($row['url'])
                                <a href="{{ $row['url'] }}">#{{ $row['id'] }}</a>
                            @else
                                #{{ $row['id'] }}
                            @endif
                        </td>
                        <td>{{ $row['date'] }}</td>
                        <td>{{ $row['customer'] }}</td>
                        <td>{{ $row['module_label'] }}</td>
                        <td>{{ $row['payment_label'] }}</td>
                        <td>{{ $row['delivered_by'] }}</td>
                        <td class="text-end font-weight-bold">{{ $row['amount'] }}</td>
                        <td><span class="bo-order-status bo-order-status--{{ $row['status'] }}">{{ $row['status_label'] }}</span></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="bo-table-footer">
            <span>{{ (isSingularCount($orders->total()) ? translate(':from–:to of :total record', ['from' => $orders->firstItem(), 'to' => $orders->lastItem(), 'total' => $orders->total()]) : translate(':from–:to of :total records', ['from' => $orders->firstItem(), 'to' => $orders->lastItem(), 'total' => $orders->total()])) }}</span>
            {{ $orders->links() }}
        </div>
    @else
        @include('admin-views.analytics.partials._empty-list', ['message' => translate('No orders in this period')])
    @endif
</div>

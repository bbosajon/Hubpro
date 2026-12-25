<div class="bo-panel bo-details">
    <div class="bo-panel__head">
        <div>
            <div class="bo-section-label mb-1">{{ translate('Order details') }}</div>
            <div class="bo-section-caption mb-0 mt-0">{{ (isSingularCount(number_format($orders->total())) ? translate(':count record', ['count' => number_format($orders->total())]) : translate(':count records', ['count' => number_format($orders->total())])) }}</div>
        </div>
        <div class="d-flex gap-2">
            <form method="GET" action="{{ route('admin.analytics.order-overview') }}" class="bo-search">
                @foreach(request()->except(['search', 'page']) as $key => $value)
                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                @endforeach
                <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="{{ translate('Search orders') }}" aria-label="{{ translate('Search orders') }}">
            </form>
            <a href="{{ route('admin.analytics.order-overview.export', request()->except('page')) }}" class="btn bo-btn-outline"><i class="fi fi-rr-download"></i> {{ translate('Export') }}</a>
        </div>
    </div>
    @if(count($orderRows))
        <div class="bo-table-wrap">
            <table class="bo-table">
                <thead>
                <tr>
                    <th>@include('admin-views.analytics.partials._sort-link', ['link' => $sortLinks['id'], 'label' => translate('Order ID')])</th>
                    <th>@include('admin-views.analytics.partials._sort-link', ['link' => $sortLinks['date'], 'label' => translate('Order date')])</th>
                    <th>{{ translate('Customer') }}</th>
                    <th>{{ translate('Vendor') }}</th>
                    <th>{{ translate('Module') }}</th>
                    <th>@include('admin-views.analytics.partials._sort-link', ['link' => $sortLinks['status'], 'label' => translate('Order status')])</th>
                    <th class="text-end">@include('admin-views.analytics.partials._sort-link', ['link' => $sortLinks['amount'], 'label' => translate('Order amount')])</th>
                </tr>
                </thead>
                <tbody>
                @foreach($orderRows as $row)
                    <tr>
                        <td>@if($row['url'])<a href="{{ $row['url'] }}">#{{ $row['id'] }}</a>@else#{{ $row['id'] }}@endif</td>
                        <td>{{ $row['date'] }}</td>
                        <td>
                            @if($row['customer_url'])
                                <a href="{{ $row['customer_url'] }}" class="bo-table__link">{{ $row['customer'] }}</a>
                            @else
                                {{ $row['customer'] }}
                            @endif
                        </td>
                        <td>
                            @if($row['store_url'])
                                <a href="{{ $row['store_url'] }}" class="bo-table__link">{{ $row['store'] }}</a>
                            @else
                                {{ $row['store'] }}
                            @endif
                        </td>
                        <td><span class="bo-module-badge bo-module-badge--{{ $row['module'] }}">{{ $row['module_label'] }}</span></td>
                        <td><span class="bo-order-status bo-order-status--{{ $row['status'] }}">{{ $row['status_label'] }}</span></td>
                        <td class="text-end font-weight-bold">{{ $row['amount'] }}</td>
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

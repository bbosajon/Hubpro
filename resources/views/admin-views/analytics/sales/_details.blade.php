<div class="bo-panel bo-details">
    <div class="bo-panel__head">
        <div>
            <div class="bo-section-label mb-1">{{ translate('Sales details') }}</div>
            <div class="bo-section-caption mb-0 mt-0">{{ (isSingularCount(number_format($details->total())) ? translate(':count record', ['count' => number_format($details->total())]) : translate(':count records', ['count' => number_format($details->total())])) }}</div>
        </div>
        <div class="d-flex gap-2">
            <form method="GET" action="{{ route('admin.analytics.sales-overview') }}" class="bo-search">
                @foreach(request()->except(['search', 'page']) as $key => $value)
                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                @endforeach
                <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="{{ translate('Search products') }}" aria-label="{{ translate('Search products') }}">
            </form>
            <a href="{{ route('admin.analytics.sales-overview.export', request()->except('page')) }}" class="btn bo-btn-outline"><i class="fi fi-rr-download"></i> {{ translate('Export') }}</a>
        </div>
    </div>
    @if(count($detailRows))
        <div class="bo-table-wrap">
            <table class="bo-table">
                <thead>
                <tr>
                    <th>@include('admin-views.analytics.partials._sort-link', ['link' => $sortLinks['product'], 'label' => translate('Product')])</th>
                    <th>{{ translate('Store') }}</th>
                    <th>{{ translate('Module') }}</th>
                    <th>{{ translate('Category') }}</th>
                    <th>{{ translate('Brand') }}</th>
                    <th class="text-end">@include('admin-views.analytics.partials._sort-link', ['link' => $sortLinks['qty'], 'label' => translate('Qty sold')])</th>
                    <th class="text-end">@include('admin-views.analytics.partials._sort-link', ['link' => $sortLinks['amount'], 'label' => translate('Sales amount')])</th>
                    <th class="text-end">@include('admin-views.analytics.partials._sort-link', ['link' => $sortLinks['date'], 'label' => translate('Sales date')])</th>
                </tr>
                </thead>
                <tbody>
                @foreach($detailRows as $row)
                    <tr>
                        <td>{{ $row['product'] }}</td>
                        <td>{{ $row['store'] }}</td>
                        <td><span class="bo-module-badge bo-module-badge--{{ $row['module'] }}">{{ $row['module_label'] }}</span></td>
                        <td>{{ $row['category'] }}</td>
                        <td>{{ $row['brand'] }}</td>
                        <td class="text-end">{{ $row['quantity'] }}</td>
                        <td class="text-end font-weight-bold">{{ $row['amount'] }}</td>
                        <td class="text-end">{{ $row['date'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="bo-table-footer">
            <span>{{ (isSingularCount($details->total()) ? translate(':from–:to of :total record', ['from' => $details->firstItem(), 'to' => $details->lastItem(), 'total' => $details->total()]) : translate(':from–:to of :total records', ['from' => $details->firstItem(), 'to' => $details->lastItem(), 'total' => $details->total()])) }}</span>
            {{ $details->links() }}
        </div>
    @else
        @include('admin-views.analytics.partials._empty-list', ['message' => translate('No sales in this period')])
    @endif
</div>

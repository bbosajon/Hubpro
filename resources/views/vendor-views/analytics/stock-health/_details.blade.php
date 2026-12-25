<div class="bo-panel bo-details">
    <div class="bo-panel__head">
        <div>
            <div class="bo-section-label mb-1">{{ translate('Stock details') }}</div>
            <div class="bo-section-caption mb-0 mt-0">{{ (isSingularCount(number_format($products->total())) ? translate(':count product', ['count' => number_format($products->total())]) : translate(':count products', ['count' => number_format($products->total())])) }} · {{ translate('Current snapshot') }}</div>
        </div>
        <div class="d-flex gap-2">
            <form method="GET" action="{{ $filterUrl }}" class="bo-search">
                @foreach(request()->except(['search', 'page']) as $key => $value)
                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                @endforeach
                <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="{{ translate('Search products') }}" aria-label="{{ translate('Search products') }}">
            </form>
            <a href="{{ $exportUrl }}" class="btn bo-btn-outline"><i class="fi fi-rr-download"></i> {{ translate('Export') }}</a>
        </div>
    </div>
    @if(count($productRows))
        <div class="bo-table-wrap">
            <table class="bo-table">
                <thead>
                <tr>
                    <th>{{ translate('Product') }}</th>
                    <th>{{ translate('Category') }}</th>
                    <th>{{ translate('Variants out') }}</th>
                    <th class="text-end">{{ translate('Stock units') }}</th>
                    <th class="text-end">{{ translate('Restock requests') }}</th>
                    <th>{{ translate('Stock status') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach($productRows as $row)
                    <tr>
                        <td>@if($row['url'])<a href="{{ $row['url'] }}" class="bo-section-link">{{ $row['name'] }}</a>@else{{ $row['name'] }}@endif</td>
                        <td class="bo-vendor-stock__muted">{{ $row['category'] }}</td>
                        <td class="bo-vendor-stock__muted">{{ $row['variants_out'] }}</td>
                        <td class="text-end font-weight-bold bo-stock-units--{{ $row['band'] }}">{{ $row['units'] }}</td>
                        <td class="text-end font-weight-bold">{{ $row['restock_requests'] }}</td>
                        <td><span class="bo-status__pill bo-stock-pill--{{ $row['band'] }}"><span class="bo-dot bo-dot--{{ $row['band'] }}"></span>{{ $row['band_label'] }}</span></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="bo-table-footer">
            <span>{{ (isSingularCount($products->total()) ? translate(':from–:to of :total product', ['from' => $products->firstItem(), 'to' => $products->lastItem(), 'total' => $products->total()]) : translate(':from–:to of :total products', ['from' => $products->firstItem(), 'to' => $products->lastItem(), 'total' => $products->total()])) }}</span>
            {{ $products->links() }}
        </div>
    @else
        @include('admin-views.analytics.partials._empty-list', ['message' => translate('No products found')])
    @endif
</div>

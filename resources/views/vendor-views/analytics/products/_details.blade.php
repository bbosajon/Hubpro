<div class="bo-panel bo-details">
    <div class="bo-panel__head">
        <div>
            <div class="bo-section-label mb-1">{{ translate('Product details') }}</div>
            <div class="bo-section-caption mb-0 mt-0">{{ (isSingularCount(number_format($products->total())) ? translate(':count product', ['count' => number_format($products->total())]) : translate(':count products', ['count' => number_format($products->total())])) }} · {{ translate('Units sold and sales in the selected dates') }}</div>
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
                    @if($hasModuleColumn ?? false)
                        <th>{{ translate('Module') }}</th>
                    @endif
                    <th>{{ translate('Category') }}</th>
                    <th>{{ translate('Type') }}</th>
                    <th class="text-end">{{ translate('Price') }}</th>
                    @unless($isAuctionReport)
                        <th class="text-end">{{ translate('Stock') }}</th>
                    @endunless
                    <th class="text-end">{{ translate('Units sold') }}</th>
                    <th class="text-end">{{ translate('Sales') }}</th>
                    @unless($isAuctionReport)
                        <th class="text-end">{{ translate('Rating') }}</th>
                    @endunless
                    <th>{{ translate('Status') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach($productRows as $row)
                    <tr>
                        <td>{{ $row['name'] }}</td>
                        @if($hasModuleColumn ?? false)
                            <td>{{ $row['module'] }}</td>
                        @endif
                        <td>{{ $row['category'] }}</td>
                        <td><span class="bo-owner-badge {{ $row['is_digital'] ? 'bo-owner-badge--inhouse' : '' }}">{{ $row['type'] }}</span></td>
                        <td class="text-end font-weight-bold">{{ $row['price'] }}</td>
                        @unless($isAuctionReport)
                            <td class="text-end {{ $row['out_of_stock'] ? 'bo-negative' : '' }}">{{ $row['stock'] }}</td>
                        @endunless
                        <td class="text-end">{{ $row['units'] }}</td>
                        <td class="text-end" title="{{ $row['full_sales'] }}">{{ $row['sales'] }}</td>
                        @unless($isAuctionReport)
                            <td class="text-end">{{ $row['rating'] }}</td>
                        @endunless
                        <td><span class="bo-status__pill bo-status-pill--{{ $row['status']['key'] }}">{{ $row['status']['label'] }}</span></td>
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

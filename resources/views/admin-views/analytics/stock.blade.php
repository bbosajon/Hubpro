@extends('admin-views.analytics.layout')

@section('title', translate('Stock Health'))

@section('analytics-body')
    <div class="bo-stock-page">
        <div class="bo-section-label mb-1">{{ translate('Stock health overview') }}</div>
        <div class="bo-section-caption">{{ translate('Marketplace-wide stock of physical products') }}</div>
        <div class="bo-kpis bo-kpis--3 bo-stock-kpis mb-4">
            <div class="bo-kpi">
                <div class="bo-kpi__label">{{ translate('Total stock') }}</div>
                <div class="bo-kpi__value">{{ $overview['units'] }}</div>
                <div class="bo-bar__meta">{{ $overview['products'] }}</div>
                <div class="bo-stock-kpi__foot"><span class="bo-dot bo-dot--completed"></span>{{ $overview['healthy'] }}</div>
            </div>
            <div class="bo-kpi bo-tint-amber">
                <div class="bo-stock-kpi__head"><span class="bo-kpi__label bo-text-amber">{{ translate('Low stock') }}</span><i class="fi fi-rr-triangle-warning bo-text-amber" aria-hidden="true"></i></div>
                <div class="bo-kpi__value bo-text-amber">{{ $overview['low'] }}</div>
                <div class="bo-bar__meta bo-text-amber">{{ translate('Products at or under the low stock limit') }}</div>
                <div class="bo-bar__track mt-2"><div class="bo-bar__fill bo-bar__fill--amber" style="width: {{ $overview['low_share'] }}%"></div></div>
                <div class="bo-bar__meta">{{ translate(':percent% of all products', ['percent' => $overview['low_share']]) }}</div>
            </div>
            <div class="bo-kpi bo-tint-bad">
                <div class="bo-stock-kpi__head"><span class="bo-kpi__label bo-text-bad">{{ translate('Out of stock') }}</span><i class="fi fi-rr-cross-circle bo-text-bad" aria-hidden="true"></i></div>
                <div class="bo-kpi__value bo-text-bad">{{ $overview['out'] }}</div>
                <div class="bo-bar__meta bo-text-bad">{{ translate('Products with no stock') }}</div>
                <div class="bo-bar__track mt-2"><div class="bo-bar__fill bo-bar__fill--bad" style="width: {{ $overview['out_share'] }}%"></div></div>
                <div class="bo-bar__meta">{{ translate(':percent% of all products', ['percent' => $overview['out_share']]) }}</div>
            </div>
        </div>
        <div class="bo-section-label mb-1">{{ translate('In-house stock') }}</div>
        <div class="bo-section-caption">{{ translate('Stock of marketplace-owned products') }} · {{ (isSingularCount($overview['in_house_products']) ? translate(':count product', ['count' => $overview['in_house_products']]) : translate(':count products', ['count' => $overview['in_house_products']])) }}</div>
        <div class="bo-panel bo-stock-inhouse mb-4">
            <div class="bo-stock-inhouse__bands">
                <div class="bo-split">
                    @foreach($inHouse as $band)
                        @if($band['share'] > 0)
                            <div class="bo-split__part bo-split__part--{{ $band['key'] }}" style="width: {{ $band['share'] }}%"></div>
                        @endif
                    @endforeach
                </div>
                <div class="mt-3">
                    @foreach($inHouse as $band)
                        <div class="bo-stock-band">
                            <span class="bo-bar__name text-capitalize"><span class="bo-dot bo-dot--{{ $band['key'] }}"></span>{{ $band['label'] }}</span>
                            <span class="bo-bar__track"><span class="bo-bar__fill bo-bar__fill--{{ $band['key'] }} d-block" style="width: {{ $band['share'] }}%"></span></span>
                            <strong>{{ $band['count'] }}</strong>
                            <span class="bo-bar__meta">{{ $band['share'] }}%</span>
                        </div>
                    @endforeach
                </div>
            </div>
            <div class="bo-stock-inhouse__attention">
                <h3 class="bo-panel__title mb-3">{{ translate('In-house products requiring attention') }}</h3>
                @if(count($attention))
                    <div class="bo-attention-grid">
                        @foreach($attention as $product)
                            <div class="bo-attention-card bo-attention-card--{{ $product['band'] }}">
                                <div>
                                    <div class="bo-attention-card__name">{{ $product['name'] }}</div>
                                    <div class="bo-bar__meta">{{ $product['category'] }}</div>
                                </div>
                                <div class="text-end">
                                    <div class="bo-attention-card__units">{{ $product['units'] }}</div>
                                    <div class="bo-bar__meta">{{ translate('Units') }}</div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @else
                    <div class="bo-empty">{{ translate('Every in-house product is above the low stock limit') }}</div>
                @endif
            </div>
        </div>
        <div class="bo-section-label mb-1">{{ translate('Vendor stock summary') }}</div>
        <div class="bo-section-caption">{{ translate('Vendors with low stock or out-of-stock products') }}</div>
        <div class="bo-kpis bo-kpis--3 bo-stock-kpis bo-stock-kpis--vendors mb-3">
            <div class="bo-kpi">
                <div class="bo-kpi__label">{{ translate('Vendors with listed products') }}</div>
                <div class="bo-kpi__value">{{ $vendorSummary['active'] }}</div>
            </div>
            <div class="bo-kpi bo-tint-amber">
                <div class="bo-kpi__label bo-text-amber">{{ translate('Vendors with low stock') }}</div>
                <div class="bo-kpi__value bo-text-amber">{{ $vendorSummary['with_low'] }}</div>
                <div class="bo-bar__meta">{{ translate(':percent% of vendors with listed products', ['percent' => $vendorSummary['with_low_share']]) }}</div>
            </div>
            <div class="bo-kpi bo-tint-bad">
                <div class="bo-kpi__label bo-text-bad">{{ translate('Vendors with out-of-stock products') }}</div>
                <div class="bo-kpi__value bo-text-bad">{{ $vendorSummary['with_out'] }}</div>
                <div class="bo-bar__meta">{{ translate(':percent% of vendors with listed products', ['percent' => $vendorSummary['with_out_share']]) }}</div>
            </div>
        </div>
        <div class="bo-panel bo-stock-risk mb-4">
            <div class="bo-panel__head">
                <h3 class="bo-panel__title mb-0">{{ translate('Vendors with inventory risk') }}</h3>
                <div class="d-flex gap-3 bo-bar__meta"><span><span class="bo-dot bo-dot--low"></span>{{ translate('Low stock') }}</span><span><span class="bo-dot bo-dot--out"></span>{{ translate('Out of stock') }}</span></div>
            </div>
            @forelse($vendorSummary['rows'] as $row)
                <div class="bo-risk-row">
                    <span class="bo-bar__meta">{{ $row['rank'] }}</span>
                    <div><div class="bo-bar__name">{{ $row['name'] }}</div><div class="bo-bar__meta">{{ $row['listed'] }}</div></div>
                    <div><div class="bo-bar__meta bo-text-amber">{{ $row['low'] }}</div><div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--amber" style="width: {{ $row['low_bar'] }}%"></div></div></div>
                    <div><div class="bo-bar__meta bo-text-bad">{{ $row['out'] }}</div><div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--bad" style="width: {{ $row['out_bar'] }}%"></div></div></div>
                </div>
            @empty
                <div class="bo-empty">{{ translate('No vendor has low or out-of-stock products') }}</div>
            @endforelse
        </div>
        <div class="bo-panel bo-details">
            <div class="bo-panel__head">
                <div>
                    <div class="bo-section-label mb-1">{{ translate('Stock details') }}</div>
                    <div class="bo-section-caption mb-0 mt-0">{{ (isSingularCount(number_format($products->total())) ? translate(':count record', ['count' => number_format($products->total())]) : translate(':count records', ['count' => number_format($products->total())])) }}</div>
                </div>
                <div class="d-flex gap-2">
                    <form method="GET" action="{{ $filterUrl }}" class="bo-search">
                        @foreach(request()->except(['search', 'page']) as $key => $value)
                            <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                        @endforeach
                        <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="{{ translate('Search by product, shop or category') }}" aria-label="{{ translate('Search by product, shop or category') }}">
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
                            <th>{{ translate('Ownership') }}</th>
                            <th>{{ translate('Vendor') }}</th>
                            <th>{{ translate('Category') }}</th>
                            <th class="text-end">{{ translate('Stock units') }}</th>
                            <th>{{ translate('Stock status') }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($productRows as $row)
                            <tr>
                                <td>@if($row['url'])<a href="{{ $row['url'] }}" class="bo-section-link">{{ $row['name'] }}</a>@else{{ $row['name'] }}@endif</td>
                                <td><span class="bo-owner-badge {{ $row['is_in_house'] ? 'bo-owner-badge--inhouse' : '' }}">{{ $row['ownership'] }}</span></td>
                                <td>{{ $row['vendor'] }}</td>
                                <td>{{ $row['category'] }}</td>
                                <td class="text-end font-weight-bold bo-stock-units--{{ $row['band'] }}">{{ $row['units'] }}</td>
                                <td><span class="bo-status__pill bo-stock-pill--{{ $row['band'] }}"><span class="bo-dot bo-dot--{{ $row['band'] }}"></span>{{ $row['band_label'] }}</span></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="bo-table-footer">
                    <span>{{ (isSingularCount($products->total()) ? translate(':from–:to of :total record', ['from' => $products->firstItem(), 'to' => $products->lastItem(), 'total' => $products->total()]) : translate(':from–:to of :total records', ['from' => $products->firstItem(), 'to' => $products->lastItem(), 'total' => $products->total()])) }}</span>
                    {{ $products->links() }}
                </div>
            @else
                @include('admin-views.analytics.partials._empty-list', ['message' => translate('No products found')])
            @endif
        </div>
    </div>
@endsection

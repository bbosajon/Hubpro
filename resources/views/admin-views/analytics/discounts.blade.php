@extends('admin-views.analytics.layout')

@section('title', translate('Discount Performance'))

@section('analytics-body')
    <div class="bo-section-label mb-1">{{ translate('Discount KPIs') }}</div>
    <div class="bo-kpis bo-kpis--4 mb-3">
        @foreach($kpis as $card)
            <div class="bo-kpi">
                <div class="bo-kpi__label"><i class="fi {{ $card['icon'] }} bo-text-blue"></i> {{ $card['label'] }}</div>
                <div class="bo-kpi__value bo-text-blue" @if(!empty($card['full_value'])) title="{{ $card['full_value'] }}" @endif>{{ $card['value'] }}</div>
                <div class="bo-kpi__compare">@include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])<span @if(!empty($card['full_value'])) title="{{ $card['full_previous'] }}" @endif>{{ $filters['previous_label'] }} {{ $card['previous'] }}</span></div>
            </div>
        @endforeach
    </div>
    <div class="bo-panel bo-mix mb-4">
        <div class="bo-section-label">{{ translate('Discount mix by type') }}</div>
        <div class="bo-split">
            @foreach($types as $type)
                @if($type['share'] > 0)
                    <div class="bo-split__part bo-bar__fill--{{ $type['tone'] }}" style="width: {{ $type['share'] }}%">{{ $type['share'] >= 8 ? $type['label'].' '.$type['share'].'%' : '' }}</div>
                @endif
            @endforeach
        </div>
        <div class="bo-mix__legend">
            @foreach($types as $type)
                <span><span class="bo-mix__swatch bo-bar__fill--{{ $type['tone'] }}"></span>{{ $type['label'] }} ({{ $type['share'] }}%)</span>
            @endforeach
        </div>
    </div>
    <div class="bo-section-label mb-1">{{ translate('Discount usage analysis') }}</div>
    <div class="bo-section-caption">{{ translate('Orders that used each kind of discount') }}</div>
    <div class="bo-panel mb-4">
        <h3 class="bo-panel__title mb-3">{{ translate('Discount orders by type') }}</h3>
        @foreach($types as $type)
            <div class="mb-3">
                <div class="bo-bar__row"><span class="bo-bar__name text-capitalize">{{ $type['label'] }}</span><span class="bo-bar__amount bo-text-blue">{{ $type['orders'] }}</span></div>
                <div class="bo-bar__track bo-bar__track--thick"><div class="bo-bar__fill bo-bar__fill--{{ $type['tone'] }}" style="width: {{ $type['orders_bar'] }}%"></div></div>
            </div>
        @endforeach
    </div>
    <div class="bo-section-label mb-1">{{ translate('Discount impact') }}</div>
    <div class="bo-section-caption">{{ translate('Discount value, orders and sales side by side') }}</div>
    <div class="bo-panel mb-4">
        <h3 class="bo-panel__title mb-3">{{ translate('Performance by type') }}</h3>
        <div class="bo-table-wrap">
            <table class="bo-table">
                <thead>
                <tr>
                    <th>{{ translate('Discount type') }}</th>
                    <th>{{ translate('Discount value') }}</th>
                    <th>{{ translate('Orders generated') }}</th>
                    <th>{{ translate('Attributed sales') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach($types as $type)
                    <tr>
                        <td><span class="bo-status__pill bo-discount-pill--{{ $type['key'] }}">{{ $type['label'] }}</span></td>
                        <td><span class="bo-inline-bar"><span class="bo-bar__fill--retail" style="width: {{ max($type['discount_bar'], 4) }}%"></span></span> <span title="{{ $type['full_discount'] }}">{{ $type['discount'] }}</span></td>
                        <td><span class="bo-inline-bar"><span class="bo-bar__fill--violet" style="width: {{ max($type['orders_bar'], 4) }}%"></span></span> {{ $type['orders'] }}</td>
                        <td><span class="bo-inline-bar"><span class="bo-bar__fill--amber" style="width: {{ max($type['sales_bar'], 4) }}%"></span></span> <span title="{{ $type['full_sales'] }}">{{ $type['sales'] }}</span></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
    <div class="bo-section-label mb-1">{{ translate('Discount trends') }}</div>
    <div class="bo-section-caption">{{ translate('Discount value this period against the previous period') }}</div>
    <div class="bo-card bo-trend">
        <div class="bo-panel__head mb-0">
            <h3 class="bo-panel__title mb-0">{{ translate('Discount value trend') }}</h3>
            @if($filters['has_interval_choice'])
                <div class="bo-segmented" role="group" aria-label="{{ translate('Interval') }}">
                    @foreach($filters['intervals'] as $value => $label)
                        <button type="button" class="{{ $filters['interval'] === $value ? 'active' : '' }}" data-report-interval-button="{{ $value }}">{{ $label }}</button>
                    @endforeach
                </div>
            @endif
        </div>
        <div id="discount-trend-chart" class="bo-trend__chart mt-2" data-report-chart="{{ json_encode($trend['chart']) }}"></div>
    </div>
    <div class="bo-period-compare bo-period-compare--standalone">
        <div class="bo-period-card">
            <div class="bo-period-card__label">{{ $filters['current_label'] }}</div>
            <div class="bo-period-card__row"><span>{{ translate('Discount value') }}</span><strong title="{{ $trend['full_current'] }}">{{ $trend['current']['value'] }}</strong></div>
            <div class="bo-period-card__row"><span>{{ translate('Orders generated') }}</span><strong>{{ $trend['current']['orders'] }}</strong></div>
        </div>
        <div class="bo-period-card">
            <div class="bo-period-card__label">{{ $filters['previous_label'] }}</div>
            <div class="bo-period-card__row"><span>{{ translate('Discount value') }}</span><strong title="{{ $trend['full_previous'] }}">{{ $trend['previous']['value'] }}</strong></div>
            <div class="bo-period-card__row"><span>{{ translate('Orders generated') }}</span><strong>{{ $trend['previous']['orders'] }}</strong></div>
        </div>
        <div class="bo-period-card">
            <div class="bo-period-card__label">{{ translate('Change') }}</div>
            <div class="bo-period-card__row"><span>{{ translate('Value shift') }}</span><span class="bo-period-card__shift"><strong title="{{ $trend['full_value_shift'] }}">{{ $trend['value_shift'] }}</strong>@include('admin-views.analytics.partials._growth-badge', ['growth' => $trend['value_growth']])</span></div>
            <div class="bo-period-card__row"><span>{{ translate('Order shift') }}</span><span class="bo-period-card__shift"><strong>{{ $trend['order_shift'] }}</strong>@include('admin-views.analytics.partials._growth-badge', ['growth' => $trend['order_growth']])</span></div>
        </div>
    </div>
    <div class="bo-panel">
        <div class="bo-panel__head">
            <div>
                <div class="bo-section-label mb-1">{{ translate('Discount details') }}</div>
                <div class="bo-section-caption mb-0 mt-0">{{ translate('Discounted products sold in the selected dates') }}</div>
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
                        <th>{{ translate('Discount type') }}</th>
                        <th class="text-end">{{ translate('Sales') }}</th>
                        <th class="text-end">{{ translate('Orders') }}</th>
                        <th class="text-end">{{ translate('Per unit discount') }}</th>
                        <th class="text-end">{{ translate('Discount value') }}</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($productRows as $row)
                        <tr>
                            <td class="font-weight-bold">{{ $row['name'] }}</td>
                            <td><span class="bo-status__pill bo-discount-pill--{{ $row['type'] }}">{{ $row['type_label'] }}</span></td>
                            <td class="text-end font-weight-bold">{{ $row['sales'] }}</td>
                            <td class="text-end">{{ $row['orders'] }}</td>
                            <td class="text-end">{{ $row['per_unit_discount'] }}</td>
                            <td class="text-end">{{ $row['discount'] }}</td>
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
            @include('admin-views.analytics.partials._empty-list', ['message' => translate('No discounted products were sold in this period')])
        @endif
    </div>
@endsection

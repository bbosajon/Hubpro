@extends('admin-views.analytics.layout')

@section('title', translate('Coupon Performance'))

@section('analytics-body')
    <div class="bo-kpis bo-kpis--3 bo-coupon-kpis mb-3">
        @foreach($kpis as $card)
            <div class="bo-kpi">
                <div class="bo-coupon-kpi__head"><span class="bo-coupon-kpi__icon bo-coupon-kpi__icon--{{ $card['tone'] }}"><i class="fi {{ $card['icon'] }}"></i></span><span class="bo-coupon-kpi__label">{{ $card['label'] }}</span></div>
                <div class="bo-kpi__value" @if(!empty($card['full_value'])) title="{{ $card['full_value'] }}" @endif>{{ $card['value'] }}</div>
                <div class="bo-kpi__compare">@include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])@isset($card['previous'])<span>{{ $filters['previous_label'] }} {{ $card['previous'] }}</span>@else<span>{{ translate('Vs previous period') }}</span>@endisset</div>
            </div>
        @endforeach
    </div>
    <div class="bo-panel mb-4">
        <h3 class="bo-panel__title mb-3">{{ translate('Order distribution') }}</h3>
        @forelse($distribution as $row)
            <div class="mb-3">
                <div class="bo-bar__row">
                    <span class="bo-bar__name">{{ $row['code'] }}</span>
                    <span class="bo-bar__amount">{{ $row['orders'] }} <span class="bo-bar__meta">({{ translate(':percent% of coupon orders', ['percent' => $row['share']]) }})</span></span>
                </div>
                <div class="bo-bar__track bo-bar__track--thick"><div class="bo-bar__fill bo-bar__fill--{{ $row['tone'] }}" style="width: {{ $row['bar'] }}%"></div></div>
            </div>
        @empty
            <div class="bo-empty">{{ translate('No coupon was redeemed in this period') }}</div>
        @endforelse
    </div>
    <div class="bo-section-label mb-1">{{ translate('Coupon performance metrics') }}</div>
    <div class="bo-kpis bo-kpis--3 bo-coupon-metrics mb-3">
        <div class="bo-kpi"><div class="bo-kpi__label">{{ translate('Orders generated') }}</div><div class="bo-kpi__value mb-0">{{ $metrics['orders'] }}</div></div>
        <div class="bo-kpi"><div class="bo-kpi__label">{{ translate('Sales generated') }}</div><div class="bo-kpi__value bo-text-good mb-0" title="{{ $metrics['full_sales'] }}">{{ $metrics['sales'] }}</div></div>
        <div class="bo-kpi"><div class="bo-kpi__label">{{ translate('Discount value redeemed') }}</div><div class="bo-kpi__value bo-text-blue mb-0" title="{{ $metrics['full_discount'] }}">{{ $metrics['discount'] }}</div></div>
    </div>
    @if(count($metrics['rows']))
        <div class="bo-panel mb-4">
            <div class="bo-table-wrap">
                <table class="bo-table">
                    <thead>
                    <tr>
                        <th>{{ translate('Coupon') }}</th>
                        <th class="text-end">{{ translate('Orders') }}</th>
                        <th class="text-end">{{ translate('Sales') }}</th>
                        <th class="text-end">{{ translate('Discount value') }}</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($metrics['rows'] as $row)
                        <tr>
                            <td class="font-weight-bold bo-text-blue">{{ $row['code'] }}</td>
                            <td class="text-end">{{ $row['orders'] }}</td>
                            <td class="text-end font-weight-bold">{{ $row['sales'] }}</td>
                            <td class="text-end bo-text-bad">{{ $row['discount'] }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
    <div class="bo-card bo-trend">
        <div class="bo-panel__head mb-0">
            <h3 class="bo-panel__title mb-0">{{ translate('Coupon sales trend') }}</h3>
            @if($filters['has_interval_choice'])
                <div class="bo-segmented" role="group" aria-label="{{ translate('Interval') }}">
                    @foreach($filters['intervals'] as $value => $label)
                        <button type="button" class="{{ $filters['interval'] === $value ? 'active' : '' }}" data-report-interval-button="{{ $value }}">{{ $label }}</button>
                    @endforeach
                </div>
            @endif
        </div>
        <div id="coupon-trend-chart" class="bo-trend__chart mt-2" data-report-chart="{{ json_encode($trend['chart']) }}"></div>
        <div class="bo-period-compare">
            <div class="bo-period-card"><div class="bo-period-card__label">{{ $filters['current_label'] }}</div><div class="bo-period-card__row"><span>{{ translate('Total sales generated') }}</span><strong title="{{ $trend['full_current'] }}">{{ $trend['current'] }}</strong></div></div>
            <div class="bo-period-card"><div class="bo-period-card__label">{{ $filters['previous_label'] }}</div><div class="bo-period-card__row"><span>{{ translate('Total sales generated') }}</span><strong title="{{ $trend['full_previous'] }}">{{ $trend['previous'] }}</strong></div></div>
            <div class="bo-period-card"><div class="bo-period-card__label">{{ translate('Growth and trend') }}</div><div class="bo-period-card__row"><span>{{ translate('Net sales performance') }}</span>@include('admin-views.analytics.partials._growth-badge', ['growth' => $trend['growth']])</div></div>
        </div>
    </div>
    <div class="bo-panel">
        <div class="bo-panel__head">
            <div>
                <div class="bo-section-label mb-1">{{ translate('Coupon details') }}</div>
                <div class="bo-section-caption mb-0 mt-0">{{ (isSingularCount(number_format($coupons->total())) ? translate(':count record', ['count' => number_format($coupons->total())]) : translate(':count records', ['count' => number_format($coupons->total())])) }} · {{ translate('Usage in the selected dates') }}</div>
            </div>
            <div class="d-flex gap-2">
                <form method="GET" action="{{ $filterUrl }}" class="bo-search">
                    @foreach(request()->except(['search', 'page']) as $key => $value)
                        <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                    @endforeach
                    <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="{{ translate('Search coupons') }}" aria-label="{{ translate('Search coupons') }}">
                </form>
                <a href="{{ $exportUrl }}" class="btn bo-btn-outline"><i class="fi fi-rr-download"></i> {{ translate('Export') }}</a>
            </div>
        </div>
        @if(count($couponRows))
            <div class="bo-table-wrap">
                <table class="bo-table">
                    <thead>
                    <tr>
                        <th>{{ translate('Coupon code') }}</th>
                        <th class="text-end">{{ translate('Orders') }}</th>
                        <th class="text-end">{{ translate('Sales') }}</th>
                        <th class="text-end">{{ translate('Discount value') }}</th>
                        <th>{{ translate('Status') }}</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($couponRows as $row)
                        <tr>
                            <td><span class="font-weight-bold bo-text-blue">{{ $row['code'] }}</span></td>
                            <td class="text-end">{{ $row['orders'] }}</td>
                            <td class="text-end font-weight-bold">{{ $row['sales'] }}</td>
                            <td class="text-end bo-text-bad">{{ $row['discount'] }}</td>
                            <td><span class="bo-status__pill bo-status-pill--{{ $row['status'][0] }}">{{ $row['status'][1] }}</span></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <div class="bo-table-footer">
                <span>{{ (isSingularCount($coupons->total()) ? translate(':from–:to of :total record', ['from' => $coupons->firstItem(), 'to' => $coupons->lastItem(), 'total' => $coupons->total()]) : translate(':from–:to of :total records', ['from' => $coupons->firstItem(), 'to' => $coupons->lastItem(), 'total' => $coupons->total()])) }}</span>
                {{ $coupons->links() }}
            </div>
        @else
            @include('admin-views.analytics.partials._empty-list', ['message' => translate('No coupons found')])
        @endif
    </div>
@endsection

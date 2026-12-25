@extends('admin-views.analytics.layout')

@section('title', translate('Deliveryman Report'))

@section('analytics-body')
    <div class="bo-people">
        <div class="bo-section-label mb-1">{{ translate('Deliveryman overview') }}</div>
        <div class="bo-section-caption">{{ translate('Deliverymen and deliveries') }}</div>
        <div class="bo-kpis bo-kpis--2 mb-3">
            @foreach($overview as $card)
                <div class="bo-kpi">
                    <div class="bo-kpi__label">{{ $card['label'] }}</div>
                    <div class="bo-kpi__value">{{ $card['value'] }}</div>
                    <div class="bo-kpi__compare">@if($card['growth'])@include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])@endif<span>{{ $card['note'] }}</span></div>
                </div>
            @endforeach
        </div>
        <div class="row bo-row-gap">
            <div class="col-lg-6">
                <div class="bo-panel bo-tint-amber bo-people__cash">
                    <div>
                        <div class="bo-attention__label">{{ translate('Payout requests pending') }}</div>
                        <div class="bo-kpi__value bo-negative">{{ $strip['pending_payouts'] }}</div>
                    </div>
                    <div>
                        <div class="bo-attention__label">{{ translate('Cash in hand') }}</div>
                        <div class="bo-kpi__value">{{ $strip['cash_in_hand'] }}</div>
                    </div>
                    <div>
                        <div class="bo-attention__label">{{ translate('Withdrawable balance') }}</div>
                        <div class="bo-kpi__value">{{ $strip['withdrawable_balance'] }}</div>
                    </div>
                </div>
            </div>
            <div class="col-lg-6">
                <div class="bo-panel bo-people__gauge">
                    <h3 class="bo-panel__title">{{ translate('Active against total deliverymen') }}</h3>
                    <div class="d-flex align-items-center gap-3">
                        <div class="bo-donut-wrap">
                            <div id="deliveryman-availability-chart" data-report-chart="{{ json_encode($availability['chart']) }}"></div>
                            <div class="bo-donut-center"><strong>{{ $availability['share'] }}%</strong><span>{{ translate('Active') }}</span></div>
                        </div>
                        <div>
                            <div class="bo-kpi__value bo-kpi__value--md bo-text-good mb-0">{{ $availability['active'] }}</div>
                            <div class="bo-bar__meta mb-2">{{ translate('Active accounts') }} ({{ $availability['share'] }}%)</div>
                            <div class="bo-kpi__value bo-kpi__value--md bo-text-amber mb-0">{{ $availability['inactive'] }}</div>
                            <div class="bo-bar__meta">{{ translate('Inactive accounts') }} ({{ $availability['offline_share'] }}%)</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="bo-section-label mb-1">{{ translate('Delivery activity') }}</div>
        <div class="bo-section-caption">{{ translate('Orders assigned to deliverymen and orders completed') }}</div>
        <div class="bo-card bo-trend">
            <div class="bo-panel__head mb-0">
                <div>
                    <h3 class="bo-panel__title">{{ translate('Completed against assigned deliveries') }}</h3>
                </div>
                @if($filters['has_interval_choice'])
                    <div class="bo-segmented" role="group" aria-label="{{ translate('Interval') }}">
                        @foreach($filters['intervals'] as $value => $label)
                            <button type="button" class="{{ $filters['interval'] === $value ? 'active' : '' }}" data-report-interval-button="{{ $value }}">{{ $label }}</button>
                        @endforeach
                    </div>
                @endif
            </div>
            <div id="deliveryman-activity-chart" class="bo-trend__chart" data-chart-height="236" data-report-chart="{{ json_encode($activityChart) }}"></div>
        </div>
        <div class="bo-section-label mb-1">{{ translate('Delivery performance') }}</div>
        <div class="bo-section-caption">{{ translate('Deliveryman efficiency and fulfilment health') }}</div>
        <div class="bo-kpis bo-kpis--2 mb-3">
            @foreach($performance as $card)
                <div class="bo-kpi">
                    <div class="bo-kpi__label">{{ $card['label'] }}</div>
                    <div class="bo-kpi__value">{{ $card['value'] }}</div>
                    <div class="bo-kpi__compare">@if($card['growth'])@include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])@endif<span>{{ $card['note'] }}</span></div>
                </div>
            @endforeach
        </div>
        <div class="bo-card bo-trend">
            <h3 class="bo-panel__title">{{ translate('Fulfilment rate trends') }}</h3>
            <div class="bo-people__sub">{{ translate('Completion rate') }}</div>
            <div id="deliveryman-kpi-chart" class="bo-trend__chart" data-chart-height="240" data-report-chart="{{ json_encode($kpiChart) }}"></div>
        </div>
        <div class="bo-section-label mb-1">{{ translate('Deliveryman comparison') }}</div>
        <div class="bo-section-caption">{{ translate('Deliverymen ranked by completed deliveries') }}</div>
        <div class="bo-panel bo-people__table mb-4">
            @if(count($topCouriers))
                <div class="bo-table-wrap">
                    <table class="bo-table">
                        <thead>
                        <tr>
                            <th>{{ translate('Rank') }}</th>
                            <th>{{ translate('Deliveryman name') }}</th>
                            <th>{{ translate('Completed') }}</th>
                            <th class="text-end">{{ translate('Incentive earned') }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($topCouriers as $row)
                            <tr>
                                <td><span class="bo-rank bo-rank--{{ $row['rank'] }}">{{ $row['rank'] }}</span></td>
                                <td class="font-weight-bold">
                                    @if($row['url'])
                                        <a href="{{ $row['url'] }}" class="bo-table__link">{{ $row['name'] }}</a>
                                    @else
                                        {{ $row['name'] }}
                                    @endif
                                </td>
                                <td>{{ $row['completed'] }}</td>
                                <td class="text-end bo-text-blue font-weight-bold">{{ $row['revenue'] }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="bo-empty">{{ translate('No deliveries in this period') }}</div>
            @endif
        </div>
        <div class="bo-panel bo-people__registry">
            <div class="bo-panel__head">
                <div>
                    <h3 class="bo-panel__title">{{ translate('Deliveryman list') }}</h3>
                    <div class="bo-section-caption mb-0 mt-0">{{ (isSingularCount(number_format($deliveryMen->total())) ? translate(':count record', ['count' => number_format($deliveryMen->total())]) : translate(':count records', ['count' => number_format($deliveryMen->total())])) }} · {{ translate('Deliveries in the selected dates') }}</div>
                </div>
                <div class="d-flex gap-2">
                    <form method="GET" action="{{ $filterUrl }}" class="bo-search">
                        @foreach($searchQuery as $key => $value)
                            <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                        @endforeach
                        <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="{{ translate('Search deliverymen') }}" aria-label="{{ translate('Search deliverymen') }}">
                    </form>
                    <a href="{{ $exportUrl }}" class="btn bo-btn-outline"><i class="fi fi-rr-download"></i> {{ translate('Export') }}</a>
                </div>
            </div>
            @if(count($deliveryManRows))
                <div class="bo-table-wrap">
                    <table class="bo-table">
                        <thead>
                        <tr>
                            <th>{{ translate('Deliveryman name') }}</th>
                            <th>{{ translate('Email') }}</th>
                            <th>{{ translate('Phone') }}</th>
                            <th class="text-end">{{ translate('Deliveries') }}</th>
                            <th class="text-end">{{ translate('Cash in hand') }}</th>
                            <th class="text-end">{{ translate('Withdrawable balance') }}</th>
                            <th>{{ translate('Status') }}</th>
                            <th>{{ translate('Join date') }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($deliveryManRows as $row)
                            <tr>
                                <td class="font-weight-bold"><a href="{{ $row['url'] }}" class="bo-table__link">{{ $row['name'] }}</a></td>
                                <td class="bo-bar__meta">{{ $row['email'] }}</td>
                                <td class="bo-bar__meta">{{ $row['phone'] }}</td>
                                <td class="text-end font-weight-bold">{{ $row['deliveries'] }}</td>
                                <td class="text-end bo-text-blue">{{ $row['cash_in_hand'] }}</td>
                                <td class="text-end">{{ $row['withdrawable_balance'] }}</td>
                                <td><span class="bo-status__pill bo-status-pill--{{ $row['status'][0] }}">{{ $row['status'][1] }}</span></td>
                                <td class="bo-bar__meta">{{ $row['joined'] }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="bo-table-footer">
                    <span>{{ (isSingularCount($deliveryMen->total()) ? translate(':from–:to of :total record', ['from' => $deliveryMen->firstItem(), 'to' => $deliveryMen->lastItem(), 'total' => $deliveryMen->total()]) : translate(':from–:to of :total records', ['from' => $deliveryMen->firstItem(), 'to' => $deliveryMen->lastItem(), 'total' => $deliveryMen->total()])) }}</span>
                    {{ $deliveryMen->links() }}
                </div>
            @else
                @include('admin-views.analytics.partials._empty-list', ['message' => translate('No deliverymen found')])
            @endif
        </div>
    </div>
@endsection

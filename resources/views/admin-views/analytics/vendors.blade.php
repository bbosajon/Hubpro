@extends('admin-views.analytics.layout')

@section('title', translate('Vendor Report'))

@section('analytics-body')
    <div class="bo-people">
        <div class="bo-section-label mb-1">{{ translate('Vendor base analytics') }}</div>
        <div class="bo-section-caption">{{ translate('Vendor onboarding and growth') }} · {{ translate('Vendors are not tied to one module, so the module filter changes only the sales figures.') }}</div>
        <div class="bo-kpis bo-kpis--3 mb-3">
            @foreach($base as $card)
                <div class="bo-kpi">
                    <div class="bo-kpi__label">{{ $card['label'] }}</div>
                    <div class="bo-kpi__value">{{ $card['value'] }}</div>
                    <div class="bo-kpi__compare">@if($card['growth'])@include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])@endif<span>{{ $card['note'] }}</span></div>
                </div>
            @endforeach
        </div>
        <div class="bo-attention bo-attention--2 bo-tint-amber mb-3">
            <div class="bo-attention__item">
                <span class="bo-attention__label">{{ translate('Vendor payout requests pending') }}</span>
                <span class="bo-attention__count bo-negative">{{ $strip['pending_payouts'] }}</span>
            </div>
            <div class="bo-attention__item">
                <span class="bo-attention__label">{{ translate('Vendor wallet balance') }}</span>
                <span class="bo-attention__count">{{ $strip['wallet_balance'] }}</span>
            </div>
        </div>
        <div class="bo-card bo-trend">
            <div class="bo-panel__head mb-0">
                <div>
                    <h3 class="bo-panel__title">{{ translate('Onboarding trend') }}</h3>
                    <div class="bo-people__sub">{{ translate('New vendors registered over time') }}</div>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-3">
                    <div class="bo-people__legend">
                        <span class="bo-legend bo-legend--current">{{ $filters['current_label'] }}</span>
                    </div>
                    @if($filters['has_interval_choice'])
                        <div class="bo-segmented" role="group" aria-label="{{ translate('Interval') }}">
                            @foreach($filters['intervals'] as $value => $label)
                                <button type="button" class="{{ $filters['interval'] === $value ? 'active' : '' }}" data-report-interval-button="{{ $value }}">{{ $label }}</button>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
            <div id="vendor-onboarding-chart" class="bo-trend__chart" data-chart-height="220" data-report-chart="{{ json_encode($onboardingTrend) }}"></div>
        </div>
        <div class="bo-section-label mb-1">{{ translate('Vendor sales performance') }}</div>
        <div class="bo-section-caption">{{ translate('Sales made by vendor stores') }}</div>
        <div class="bo-kpis bo-kpis--3 mb-3">
            @foreach($sales as $card)
                <div class="bo-kpi">
                    <div class="bo-kpi__label">{{ $card['label'] }}</div>
                    <div class="bo-kpi__value" @if($card['value_title'] ?? null) title="{{ $card['value_title'] }}" @endif>{{ $card['value'] }}</div>
                    <div class="bo-kpi__compare">
                        @if($card['growth'])
                            @include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])
                        @endif
                        <span @if($card['note_title'] ?? null) title="{{ $card['note_title'] }}" @endif>{{ $card['note'] }}</span>
                    </div>
                </div>
            @endforeach
        </div>
        <div class="bo-card bo-trend">
            <div class="bo-panel__head mb-0">
                <div>
                    <h3 class="bo-panel__title">{{ translate('Sales performance comparison') }}</h3>
                    <div class="bo-people__sub">{{ translate('Vendor sales over time') }}</div>
                </div>
                <div class="d-flex flex-wrap gap-2 align-items-center">
                    @if($filters['has_interval_choice'])
                        <div class="bo-segmented" role="group" aria-label="{{ translate('Interval') }}">
                            @foreach($filters['intervals'] as $value => $label)
                                <button type="button" class="{{ $filters['interval'] === $value ? 'active' : '' }}" data-report-interval-button="{{ $value }}">{{ $label }}</button>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
            <div class="bo-trend__legend">
                <span class="bo-legend bo-legend--current">{{ $filters['current_label'] }}</span>
            </div>
            <div id="vendor-sales-chart" class="bo-trend__chart" data-chart-height="240" data-report-chart="{{ json_encode($salesComparison) }}"></div>
        </div>
        <div class="bo-section-label mb-1">{{ translate('Top performing vendors') }}</div>
        <div class="bo-section-caption">{{ translate('Ranked by sales in this period') }}</div>
        <div class="bo-panel bo-people__table mb-4">
            @if(count($topVendors))
                <div class="bo-table-wrap">
                    <table class="bo-table">
                        <thead>
                        <tr>
                            <th>{{ translate('Rank') }}</th>
                            <th>{{ translate('Vendor name') }}</th>
                            <th>{{ translate('Store name') }}</th>
                            <th class="text-end">{{ translate('Total sales') }}</th>
                            <th class="text-end">{{ translate('Orders') }}</th>
                            <th>{{ translate('Join date') }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($topVendors as $row)
                            <tr>
                                <td><span class="bo-rank bo-rank--{{ $row['rank'] }}">{{ $row['rank'] }}</span></td>
                                <td class="font-weight-bold">{{ $row['name'] }}</td>
                                <td>{{ $row['store'] }}</td>
                                <td class="text-end bo-text-blue font-weight-bold">{{ $row['sales'] }}</td>
                                <td class="text-end">{{ $row['orders'] }}</td>
                                <td class="bo-bar__meta">{{ $row['joined'] }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <div class="bo-empty">{{ translate('No vendor sales in this period') }}</div>
            @endif
        </div>
        <div class="bo-panel bo-people__registry">
            <div class="bo-panel__head">
                <div>
                    <h3 class="bo-panel__title">{{ translate('Vendor details') }}</h3>
                    <div class="bo-section-caption mb-0 mt-0">{{ (isSingularCount(number_format($vendors->total())) ? translate(':count record', ['count' => number_format($vendors->total())]) : translate(':count records', ['count' => number_format($vendors->total())])) }} · {{ translate('Sales in the selected dates') }}</div>
                </div>
                <div class="d-flex gap-2">
                    <form method="GET" action="{{ $filterUrl }}" class="bo-search">
                        @foreach($searchQuery as $key => $value)
                            <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                        @endforeach
                        <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="{{ translate('Search vendors') }}" aria-label="{{ translate('Search vendors') }}">
                    </form>
                    <a href="{{ $exportUrl }}" class="btn bo-btn-outline"><i class="fi fi-rr-download"></i> {{ translate('Export') }}</a>
                </div>
            </div>
            @if(count($vendorRows))
                <div class="bo-table-wrap">
                    <table class="bo-table">
                        <thead>
                        <tr>
                            <th>{{ translate('Vendor name') }}</th>
                            <th>{{ translate('Store name') }}</th>
                            <th>{{ translate('Email') }}</th>
                            <th>{{ translate('Phone') }}</th>
                            <th>{{ translate('Status') }}</th>
                            <th>{{ translate('Join date') }}</th>
                            <th class="text-end">{{ translate('Total sales') }}</th>
                            <th>{{ translate('Last order') }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($vendorRows as $row)
                            <tr>
                                <td><a href="{{ $row['url'] }}" class="bo-section-link">{{ $row['name'] }}</a></td>
                                <td>{{ $row['store'] }}</td>
                                <td class="bo-bar__meta">{{ $row['email'] }}</td>
                                <td class="bo-bar__meta">{{ $row['phone'] }}</td>
                                <td><span class="bo-status__pill bo-status-pill--{{ $row['status'][0] }}">{{ $row['status'][1] }}</span></td>
                                <td class="bo-bar__meta">{{ $row['joined'] }}</td>
                                <td class="text-end font-weight-bold bo-text-blue">{{ $row['sales'] }}</td>
                                <td class="bo-bar__meta">{{ $row['last_order'] }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="bo-table-footer">
                    <span>{{ (isSingularCount($vendors->total()) ? translate(':from–:to of :total record', ['from' => $vendors->firstItem(), 'to' => $vendors->lastItem(), 'total' => $vendors->total()]) : translate(':from–:to of :total records', ['from' => $vendors->firstItem(), 'to' => $vendors->lastItem(), 'total' => $vendors->total()])) }}</span>
                    {{ $vendors->links() }}
                </div>
            @else
                @include('admin-views.analytics.partials._empty-list', ['message' => translate('No vendors found')])
            @endif
        </div>
    </div>
@endsection

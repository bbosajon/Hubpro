@extends('admin-views.analytics.layout')

@section('title', translate('Customer Report'))

@section('analytics-body')
    <div class="bo-people">
        <div class="bo-section-label mb-1">{{ translate('Customer base') }}</div>
        <div class="bo-section-caption">{{ translate('Registered customers, walk-in customers excluded') }}</div>
        <div class="bo-kpis bo-kpis--4 mb-4">
            @foreach($base as $card)
                <div class="bo-kpi bo-tint-{{ $card['tone'] }}">
                    <div class="bo-kpi__label bo-text-{{ $card['tone'] }}">{{ $card['label'] }}</div>
                    <div class="bo-kpi__value bo-text-{{ $card['tone'] }}">{{ $card['value'] }}</div>
                    <div class="bo-kpi__compare">
                        @if($card['growth'])
                            @include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])
                        @endif
                        <span>{{ $card['note'] }}</span>
                    </div>
                </div>
            @endforeach
        </div>
        <div class="bo-section-label mb-1">{{ translate('Customer growth') }}</div>
        <div class="bo-section-caption">{{ translate('How the customer base changes over time') }}</div>
        <div class="bo-card bo-trend">
            <div class="bo-panel__head mb-0">
                <div>
                    <h3 class="bo-panel__title">{{ translate('Customer growth trend') }}</h3>
                </div>
                <div class="d-flex flex-wrap align-items-center gap-3">
                    <div class="bo-people__legend">
                        <span class="bo-legend bo-legend--current">{{ translate('New customers') }}</span>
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
            <div id="customer-growth-chart" class="bo-trend__chart" data-chart-height="220" data-report-chart="{{ json_encode($growthTrend) }}"></div>
        </div>
        <div class="bo-card bo-trend">
            <div class="bo-panel__head mb-0">
                <div>
                    <div class="bo-section-label mb-1">{{ translate('Customer order activity') }}</div>
                    <div class="bo-section-caption mb-0 mt-0">{{ $hasStatusFilter ? translate('Orders placed by registered customers') : translate('Auctions won by customers, on the day they sold') }}@if($hasStatusFilter) · {{ translate('The order status also filters top customers and customer details') }}@endif</div>
                    <div class="bo-people__headline">
                        <span class="bo-people__value">{{ $orderActivity['total'] }}</span>
                        @include('admin-views.analytics.partials._growth-badge', ['growth' => $orderActivity['growth']])
                        <span class="bo-bar__meta">{{ translate('Vs previous period') }}</span>
                    </div>
                </div>
                @if($hasStatusFilter)
                    <form method="GET" action="{{ $filterUrl }}">
                        @foreach($statusQuery as $key => $value)
                            <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                        @endforeach
                        <select name="status" class="form-select bo-select" data-report-auto-submit aria-label="{{ translate('Order status') }}">
                            <option value="">{{ translate('All statuses') }}</option>
                            @foreach($statusOptions as $value => $label)
                                <option value="{{ $value }}" {{ $orderStatus === $value ? 'selected' : '' }}>{{ $label }}</option>
                            @endforeach
                        </select>
                    </form>
                @endif
            </div>
            <div class="bo-people__legend">
                <span class="bo-people__swatch">{{ $orderStatusLabel }}</span>
            </div>
            <div id="customer-order-chart" class="bo-trend__chart" data-chart-height="200" data-report-chart="{{ json_encode($orderActivity['chart']) }}"></div>
        </div>
        <div class="bo-panel__head mb-0">
            <div>
                <div class="bo-section-label mb-1">{{ translate('Top customers') }}</div>
                <div class="bo-section-caption">{{ translate('Leading customers by orders or spend') }} · {{ $orderStatusLabel }}</div>
            </div>
            <div class="bo-segmented" role="group" aria-label="{{ translate('Rank by') }}">
                <button type="button" class="{{ $filters['ranking'] === 'quantity' ? 'active' : '' }}" data-report-ranking="quantity">{{ translate('By orders') }}</button>
                <button type="button" class="{{ $filters['ranking'] === 'sales' ? 'active' : '' }}" data-report-ranking="sales">{{ translate('By spend') }}</button>
            </div>
        </div>
        <div class="bo-panel mb-4 {{ $filters['ranking'] === 'sales' ? 'bo-customer-ranks--by-spend' : '' }}">
            @forelse($topCustomers as $row)
                <div class="bo-customer-rank">
                    <span class="bo-customer-rank__rank {{ $row['rank'] <= 3 ? 'bo-customer-rank__rank--top' : '' }}">{{ $row['rank'] }}</span>
                    <span class="bo-bar__name">{{ $row['name'] }}</span>
                    <span class="bo-bar__track bo-bar__track--thick"><span class="bo-bar__fill bo-bar__fill--good d-block" style="width: {{ $row['bar'] }}%"></span></span>
                    <strong>{{ $row['orders'] }}</strong>
                    <span class="bo-customer-rank__spend">{{ $row['spend'] }}</span>
                </div>
            @empty
                <div class="bo-empty">{{ translate('No customer orders in this period') }}</div>
            @endforelse
        </div>
        <div class="bo-panel bo-people__registry">
            <div class="bo-panel__head">
                <div>
                    <h3 class="bo-panel__title">{{ translate('Customer details') }}</h3>
                    <div class="bo-section-caption mb-0 mt-0">{{ (isSingularCount(number_format($customers->total())) ? translate(':count record', ['count' => number_format($customers->total())]) : translate(':count records', ['count' => number_format($customers->total())])) }} · {{ translate('Orders for') }} {{ $orderStatusLabel }}</div>
                </div>
                <div class="d-flex gap-2">
                    <form method="GET" action="{{ $filterUrl }}" class="bo-search">
                        @foreach($searchQuery as $key => $value)
                            <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                        @endforeach
                        <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="{{ translate('Search by name, phone or email') }}" aria-label="{{ translate('Search customers') }}">
                    </form>
                    <a href="{{ $exportUrl }}" class="btn bo-btn-outline"><i class="fi fi-rr-download"></i> {{ translate('Export') }}</a>
                </div>
            </div>
            @if(count($customerRows))
                <div class="bo-table-wrap">
                    <table class="bo-table">
                        <thead>
                        <tr>
                            <th>{{ translate('Customer name') }}</th>
                            <th>{{ translate('Email') }}</th>
                            <th>{{ translate('Phone') }}</th>
                            <th>{{ translate('Status') }}</th>
                            <th>{{ translate('Join date') }}</th>
                            <th class="text-end">{{ translate('Orders') }}</th>
                            <th>{{ translate('Last order') }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($customerRows as $row)
                            <tr>
                                <td><a href="{{ $row['url'] }}" class="bo-section-link">{{ $row['name'] }}</a></td>
                                <td class="bo-bar__meta">{{ $row['email'] }}</td>
                                <td class="bo-bar__meta">{{ $row['phone'] }}</td>
                                <td><span class="bo-status__pill bo-status-pill--{{ $row['status'][0] }}">{{ $row['status'][1] }}</span></td>
                                <td class="bo-bar__meta">{{ $row['joined'] }}</td>
                                <td class="text-end font-weight-bold bo-text-blue">{{ $row['orders'] }}</td>
                                <td class="bo-bar__meta">{{ $row['last_order'] }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="bo-table-footer">
                    <span>{{ (isSingularCount($customers->total()) ? translate(':from–:to of :total record', ['from' => $customers->firstItem(), 'to' => $customers->lastItem(), 'total' => $customers->total()]) : translate(':from–:to of :total records', ['from' => $customers->firstItem(), 'to' => $customers->lastItem(), 'total' => $customers->total()])) }}</span>
                    {{ $customers->links() }}
                </div>
            @else
                @include('admin-views.analytics.partials._empty-list', ['message' => translate('No customers found')])
            @endif
        </div>
    </div>
@endsection

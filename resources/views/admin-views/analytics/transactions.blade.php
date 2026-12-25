@extends('admin-views.analytics.layout')

@section('title', translate('Transactions'))

@section('analytics-body')
    <div class="bo-finance">
    <div class="bo-section-label mb-1">{{ translate('Transaction summary') }}</div>
    <div class="bo-section-caption">{{ $filters['current_label'] === translate('Current period') ? translate('This period against the previous period') : translate(':current against :previous', ['current' => $filters['current_label'], 'previous' => $filters['previous_label']]) }}</div>
    <div class="bo-kpis bo-kpis--3 mb-3">
        @foreach($summary as $card)
            <div class="bo-kpi">
                <div class="bo-kpi__label">{{ $card['label'] }}</div>
                <div class="bo-kpi__value" title="{{ $card['full_value'] }}">{{ $card['value'] }}</div>
                <div class="bo-kpi__compare">@include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])<span>{{ $filters['versus_label'] }}</span></div>
                @isset($card['bar'])
                    <div class="bo-bar__track mt-2"><div class="bo-bar__fill bo-bar__fill--{{ $card['tone'] }}" style="width: {{ $card['bar'] }}%"></div></div>
                @endisset
                <div class="bo-bar__meta">{{ $card['note'] }}</div>
            </div>
        @endforeach
    </div>
    <div class="bo-panel bo-finance-breakdown mb-4">
        <div class="bo-section-label">{{ translate('Transactions by category') }}</div>
        <div class="bo-split">
            @foreach($statuses as $item)
                @if($item['share'] > 0)
                    <div class="bo-split__part bo-split__part--{{ $item['key'] }}" style="width: {{ $item['share'] }}%" title="{{ $item['label'] }} {{ $item['share'] }}%">{{ $item['share'] }}%</div>
                @endif
            @endforeach
        </div>
        <div class="bo-finance-breakdown__legend">
            @foreach($statuses as $item)
                <span><span class="bo-dot bo-dot--{{ $item['key'] }}"></span>{{ $item['label'] }}: {{ $item['value'] }}</span>
            @endforeach
        </div>
    </div>
    <div class="bo-panel__head mb-0">
        <div>
            <div class="bo-section-label mb-1">{{ translate('Transaction activity') }}</div>
            <div class="bo-section-caption">{{ translate('Volume and value changes over time') }}</div>
        </div>
        <a href="{{ route('admin.analytics.financial-overview', request()->only(['period', 'from', 'to', 'business_module'])) }}" class="bo-section-link">{{ translate('Financial overview') }} <i class="fi fi-rr-arrow-small-right"></i></a>
    </div>
    <div class="row gx-3 bo-row-gap">
        <div class="col-lg-5">
            <div class="bo-panel">
                <div class="bo-kpi__label">{{ translate('Transaction volume') }}</div>
                <div class="bo-kpi__value">{{ $activity['volume'] }}</div>
                <div class="bo-kpi__compare mb-3">@include('admin-views.analytics.partials._growth-badge', ['growth' => $activity['volume_growth']])<span>{{ $filters['versus_label'] }}</span></div>
                <div class="bo-callout--{{ $activity['volume_tone'] }}">
                    <strong>{{ $filters['previous_label'] }}: {{ $activity['previous_volume'] }}</strong>
                    <div>{{ $activity['volume_difference'] }}</div>
                </div>
            </div>
        </div>
        <div class="col-lg-7">
            <div class="bo-panel">
                <h3 class="bo-panel__title mb-3">{{ translate('Transaction value') }}</h3>
                <div class="bo-value-compare">
                    <div><div class="bo-kpi__value mb-0" title="{{ $activity['value_full'] }}">{{ $activity['value'] }}</div><span class="bo-bar__meta">{{ $filters['current_label'] }}</span></div>
                    <div class="text-end"><div class="bo-kpi__value bo-kpi__value--sm mb-0 bo-finance-previous-value" title="{{ $activity['previous_value_full'] }}">{{ $activity['previous_value'] }}</div><span class="bo-bar__meta">{{ $filters['previous_label'] }}</span></div>
                </div>
                <div class="bo-bar__row"><span class="bo-bar__name">{{ $filters['current_label'] }}</span><span class="bo-bar__amount bo-text-navy">{{ $activity['value_full'] }}</span></div>
                <div class="bo-bar__track bo-bar__track--thick mb-3"><div class="bo-bar__fill bo-bar__fill--navy" style="width: {{ $activity['value_bar'] }}%"></div></div>
                <div class="bo-bar__row"><span class="bo-bar__name">{{ $filters['previous_label'] }}</span><span class="bo-bar__amount">{{ $activity['previous_value_full'] }}</span></div>
                <div class="bo-bar__track bo-bar__track--thick"><div class="bo-bar__fill bo-bar__fill--neutral" style="width: {{ $activity['previous_value_bar'] }}%"></div></div>
            </div>
        </div>
    </div>
    <div class="bo-section-label mb-1">{{ translate('Transaction type') }}</div>
    <div class="bo-section-caption">{{ translate('Value moved by each category') }}</div>
    <div class="row gx-3 bo-row-gap">
        <div class="col-lg-5">
            <div class="bo-panel">
                <div class="bo-kpi__label">{{ translate('Top category') }}</div>
                @if($types['top'])
                    <div class="bo-kpi__value bo-kpi__value--md bo-finance-top-type">{{ $types['top']['label'] }}</div>
                    <div class="bo-kpi__compare"><span class="bo-growth bo-growth--good">{{ $types['top']['share'] }}%</span><span>{{ translate('Of all transaction value') }}</span></div>
                @else
                    <div class="bo-empty">{{ translate('No transactions in this period') }}</div>
                @endif
            </div>
        </div>
        <div class="col-lg-7">
            <div class="bo-panel">
                <h3 class="bo-panel__title mb-3">{{ translate('Value by category') }}</h3>
                @foreach($types['rows'] as $row)
                    <div class="mb-3">
                        <div class="bo-bar__row"><span class="bo-bar__name">{{ $row['label'] }}</span><span class="bo-bar__amount">{{ $row['value'] }} ({{ $row['share'] }}%)</span></div>
                        <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--{{ $row['tone'] }}" style="width: {{ $row['share'] }}%"></div></div>
                    </div>
                @endforeach
            </div>
        </div>
    </div>
    <div class="bo-panel mb-4">
        <h3 class="bo-panel__title mb-1">{{ translate('Commission and delivery charge') }}</h3>
        <div class="bo-section-caption mb-3">{{ translate('Who earned each part, from the ledger') }}</div>
        @foreach($earnings as $row)
            <div class="mb-3">
                <div class="bo-bar__row"><span class="bo-bar__name">{{ $row['label'] }} · {{ $row['earner'] }}</span><span class="bo-bar__amount">{{ $row['value'] }} ({{ $row['share'] }}%)</span></div>
                <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--{{ $row['tone'] }}" style="width: {{ $row['share'] }}%"></div></div>
            </div>
        @endforeach
    </div>
    <div class="bo-section-label mb-1">{{ translate('Transaction categories') }}</div>
    <div class="bo-section-caption">{{ translate('Count by category and comparison') }}</div>
    <div class="row gx-3 bo-row-gap">
        <div class="col-lg-5">
            <div class="bo-panel">
                <h3 class="bo-panel__title mb-3">{{ translate('Category distribution') }}</h3>
                @foreach($statuses as $item)
                    <div class="bo-bar__row bo-finance-status"><span class="bo-bar__name"><span class="bo-dot bo-dot--{{ $item['key'] }}"></span>{{ $item['label'] }}</span><span class="bo-bar__amount">{{ $item['value'] }} ({{ $item['share'] }}%)</span></div>
                @endforeach
            </div>
        </div>
        <div class="col-lg-7">
            <div class="bo-panel">
                <h3 class="bo-panel__title mb-3">{{ translate('Category comparison') }}</h3>
                <div class="bo-pl bo-finance-rows">
                    @foreach($statuses as $item)
                        <div><span>{{ $item['label'] }}</span><span class="d-flex align-items-center gap-2"><span class="bo-bar__meta">{{ $item['comparison'] }}</span>@include('admin-views.analytics.partials._growth-badge', ['growth' => $item['growth']])</span></div>
                    @endforeach
                </div>
                <div class="bo-bar__meta mt-2">{{ $filters['current_label'] }} / {{ $filters['previous_label'] }}</div>
            </div>
        </div>
    </div>
    <div class="bo-card bo-trend">
        <div class="bo-trend__head">
            <div class="bo-trend__intro">
                <div class="bo-section-label mb-1">{{ translate('Transaction trends') }}</div>
                <p class="bo-trend__text">{{ translate('Transaction activity over time') }}</p>
            </div>
            <div class="bo-trend__headline">
                <div class="bo-section-label mb-1" data-chart-title="transaction-trend-chart">{{ $trend['tabs']['transactions'] }}</div>
                <div class="bo-trend__value" data-chart-value="transaction-trend-chart" @if($trend['headline']['transactions']['title']) title="{{ $trend['headline']['transactions']['title'] }}" @endif>{{ $trend['headline']['transactions']['value'] }}</div>
                <div class="bo-kpi__compare" data-chart-growth="transaction-trend-chart">
                    @include('admin-views.analytics.partials._growth-badge', ['growth' => $trend['headline']['transactions']['growth']])
                    <span>{{ $filters['versus_label'] }}</span>
                </div>
            </div>
            <div class="bo-trend__controls">
                @if($filters['has_interval_choice'])
                    <div class="bo-segmented" role="group" aria-label="{{ translate('Interval') }}">
                        @foreach($filters['intervals'] as $value => $label)
                            <button type="button" class="{{ $filters['interval'] === $value ? 'active' : '' }}" data-report-interval-button="{{ $value }}">{{ $label }}</button>
                        @endforeach
                    </div>
                @endif
                <div class="bo-tabs" role="tablist" aria-label="{{ translate('Metric') }}">
                    @foreach($trend['tabs'] as $key => $label)
                        <button type="button" role="tab" class="bo-tab {{ $key === 'transactions' ? 'active' : '' }}" data-chart-tab="{{ $key }}" data-chart-target="transaction-trend-chart" aria-selected="{{ $key === 'transactions' ? 'true' : 'false' }}">{{ $label }}</button>
                    @endforeach
                </div>
            </div>
        </div>
        <div class="bo-trend__legend">
            <span class="bo-legend bo-legend--current">{{ $filters['current_label'] }}</span>
        </div>
        <div id="transaction-trend-chart" class="bo-trend__chart" data-report-chart="{{ json_encode($trend) }}"></div>
    </div>
    <div class="bo-panel bo-details">
        <div class="bo-details__head">
            <h3 class="bo-details__title">{{ translate('Transaction details') }}</h3>
            <div class="d-flex flex-wrap gap-2">
                <form method="GET" action="{{ $filterUrl }}" class="bo-search bo-details__search">
                    @foreach($searchQuery as $key => $value)
                        <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                    @endforeach
                    <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="{{ translate('Search transaction') }}" aria-label="{{ translate('Search by order or transaction ID') }}">
                </form>
                @if(count($typeOptions))
                    <form method="GET" action="{{ $filterUrl }}">
                        @foreach($typeQuery as $key => $value)
                            <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                        @endforeach
                        <select name="type" class="form-select bo-select bo-details__select" data-report-auto-submit aria-label="{{ translate('Transaction type') }}">
                            <option value="">{{ translate('All types') }}</option>
                            @foreach($typeOptions as $value => $label)
                                <option value="{{ $value }}" {{ $selectedType === $value ? 'selected' : '' }}>{{ $label }}</option>
                            @endforeach
                        </select>
                    </form>
                @endif
                <a href="{{ $exportUrl }}" class="bo-details__export">{{ translate('Export') }}</a>
            </div>
        </div>
        <div class="bo-underline-tabs bo-details__tabs">
            @foreach($tabs as $item)
                <a href="{{ $item['url'] }}" class="{{ $tab === $item['key'] ? 'active' : '' }}">{{ $item['label'] }}</a>
            @endforeach
        </div>
        <p class="bo-section-caption mb-2 px-3">{{ translate('This list also shows steps the summary above does not count again, such as opening balances and a refund paid out after it was approved, so it can have more records than Total transactions.') }}</p>
        @if(count($ledgerRows))
            <div class="bo-table-wrap">
                <table class="bo-table bo-details__table">
                    <thead>
                    <tr>
                        <th>#</th>
                        <th>{{ translate('Date') }}</th>
                        <th>{{ translate('Transaction ID') }}</th>
                        <th>{{ translate('Module') }}</th>
                        <th class="text-end">{{ translate('Amount') }}</th>
                        <th class="text-end">{{ translate('Commission') }}</th>
                        <th class="text-end">{{ translate('Net') }}</th>
                        <th>{{ translate('Status') }}</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($ledgerRows as $row)
                        <tr>
                            <td>{{ $transactions->firstItem() + $loop->index }}</td>
                            <td class="bo-details__date">{{ $row['date'] }}</td>
                            <td class="bo-details__id">
                                @if($row['reference']['url'])
                                    <a href="{{ $row['reference']['url'] }}" title="{{ $row['reference']['label'] }}">{{ $row['number'] }}</a>
                                @else
                                    {{ $row['number'] }}
                                @endif
                            </td>
                            <td>{{ $row['module_label'] }}</td>
                            <td class="text-end">{{ $row['amount'] }}</td>
                            <td class="text-end">{{ $row['commission'] }}</td>
                            <td class="text-end bo-details__amount">{{ $row['net'] }}</td>
                            <td><span class="bo-details__status bo-details__status--{{ $row['status'] }}">{{ $row['status_label'] }}</span></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <div class="bo-details__footer">
                <span>{{ translate('Showing :from-:to of :total entries', ['from' => $transactions->firstItem(), 'to' => $transactions->lastItem(), 'total' => number_format($transactions->total())]) }}</span>
                {{ $transactions->links('admin-views.analytics.partials._pagination') }}
            </div>
        @else
            @include('admin-views.analytics.partials._empty-list', ['message' => $emptyMessage])
        @endif
    </div>
    </div>
@endsection

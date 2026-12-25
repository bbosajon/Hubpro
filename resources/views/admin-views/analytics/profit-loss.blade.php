@extends('admin-views.analytics.layout')

@section('title', translate('Profit & Loss'))

@section('analytics-body')
    <div class="bo-finance">
    <div class="bo-section-label mb-1">{{ translate('Profit & loss summary') }}</div>
    <div class="bo-section-caption">{{ translate('This period against the previous period') }}</div>
    <div class="bo-kpis bo-kpis--4 {{ count($cards) === 3 ? 'bo-kpis--fit-3' : '' }} mb-3">
        @foreach($cards as $card)
            <div class="bo-kpi">
                <div class="bo-panel__head mb-0"><span class="bo-kpi__label">{{ $card['label'] }}</span>@include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])</div>
                <div class="bo-kpi__value bo-kpi__value--md" title="{{ $card['title'] ?? $card['value'] }}">{{ $card['value'] }}</div>
                <div class="bo-bar__meta">{{ translate('Vs previous period') }}</div>
                <div class="bo-bar__track mt-2"><div class="bo-bar__fill bo-bar__fill--{{ $card['tone'] }}" style="width: {{ $card['bar'] }}%"></div></div>
                <div class="bo-bar__meta">{{ $card['note'] }}</div>
            </div>
        @endforeach
    </div>
    <div class="bo-panel bo-finance-breakdown mb-4">
        <div class="bo-section-label">{{ translate('Earnings share breakdown') }}</div>
        <div class="bo-split">
            @if($showsExpenses && $split['expenses_share'] > 0)<div class="bo-split__part bo-split__part--expenses" style="width: {{ $split['expenses_share'] }}%" title="{{ translate('Expenses') }} {{ $split['expenses_title'] }} ({{ $split['expenses_share'] }}%)">{{ $split['expenses_share'] }}%</div>@endif
            @if($split['profit_share'] > 0)<div class="bo-split__part bo-split__part--profit" style="width: {{ $split['profit_share'] }}%" title="{{ translate('Profit') }} {{ $split['profit_title'] }} ({{ $split['profit_share'] }}%)">{{ $split['profit_share'] }}%</div>@endif
        </div>
        <div class="bo-finance-breakdown__legend">
            @if($showsExpenses)
                <span title="{{ $split['expenses_title'] }}"><span class="bo-dot bo-dot--expenses"></span>{{ translate('Expenses share') }}: {{ $split['expenses'] }} ({{ $split['expenses_share'] }}%)</span>
            @endif
            <span title="{{ $split['profit_title'] }}"><span class="bo-dot"></span>{{ translate('Profit share') }}: {{ $split['profit'] }} ({{ $split['profit_share'] }}%)</span>
            <span class="bo-finance-breakdown__total" title="{{ $split['earnings_title'] }}">{{ translate('Admin earnings') }}: {{ $split['earnings'] }}</span>
        </div>
    </div>
    <div class="bo-section-label mb-1">{{ $showsExpenses ? translate('Earnings & expenses analysis') : translate('Earnings analysis') }}</div>
    <div class="bo-section-caption">{{ translate('Financial components behind the profit or loss') }}</div>
    <div class="row gx-3 bo-row-gap">
        <div class="col-lg-6">
            <div class="bo-panel">
                <h3 class="bo-panel__title mb-3">{{ translate('Flow analysis: revenue to profit') }}</h3>
                @foreach($flow as $row)
                    <div class="mb-3">
                        <div class="bo-bar__row"><span class="bo-bar__name">{{ $row['label'] }}</span><span class="bo-bar__amount">{{ $row['value'] }}</span></div>
                        <div class="bo-bar__track bo-bar__track--thick"><div class="bo-bar__fill bo-bar__fill--{{ $row['tone'] }}" style="width: {{ $row['bar'] }}%"></div></div>
                    </div>
                @endforeach
            </div>
        </div>
        <div class="col-lg-6">
            <div class="bo-panel">
                <h3 class="bo-panel__title mb-3">{{ translate('Profit contribution by source') }}</h3>
                @foreach($contributionTotals as $total)
                    <div class="bo-bar__row mb-2"><strong class="bo-bar__name">{{ $total['label'] }}</strong><strong class="bo-bar__amount {{ $total['negative'] ? 'bo-negative' : 'bo-text-good' }}">{{ $total['value'] }}</strong></div>
                @endforeach
                <hr class="mt-1 mb-3">
                @forelse($contribution as $row)
                    <div class="mb-3">
                        <div class="bo-bar__row"><span class="bo-bar__name">{{ $row['label'] }}</span><span class="bo-bar__amount {{ $row['negative'] ? 'bo-negative' : '' }}">{{ $row['value'] }}</span></div>
                        <div class="bo-bar__track bo-bar__track--thick"><div class="bo-bar__fill {{ $row['negative'] ? 'bo-bar__fill--bad' : 'bo-bar__fill--good' }}" style="width: {{ $row['bar'] }}%"></div></div>
                    </div>
                @empty
                    <div class="bo-empty">{{ translate('Nothing recorded in this period') }}</div>
                @endforelse
            </div>
        </div>
    </div>
    <div class="bo-section-label mb-1">{{ translate('Profit & loss trends') }}</div>
    <div class="bo-section-caption">{{ translate('Profitability movement over time') }}</div>
    <div class="bo-card bo-trend">
        <div class="d-flex justify-content-end">
            @if($filters['has_interval_choice'])
                <div class="bo-segmented" role="group" aria-label="{{ translate('Interval') }}">
                    @foreach($filters['intervals'] as $value => $label)
                        <button type="button" class="{{ $filters['interval'] === $value ? 'active' : '' }}" data-report-interval-button="{{ $value }}">{{ $label }}</button>
                    @endforeach
                </div>
            @endif
        </div>
        @if($trend['available'])
            <div id="profit-loss-trend-chart" class="bo-trend__chart mt-2" data-report-chart="{{ json_encode($trend['chart']) }}"></div>
        @else
            <div class="bo-empty">{{ translate('The trend appears once the ledger covers this period. Totals above use the existing earning and expense reports.') }}</div>
        @endif
    </div>
    <div class="bo-section-label mb-1">{{ translate('Profit & loss by module') }}</div>
    <div class="bo-section-caption">{{ translate('Module-level profitability comparison') }}</div>
    <div class="bo-kpis bo-kpis--3 mb-4">
        <div class="bo-kpi">
            <h3 class="bo-panel__title mb-2">{{ translate('By module') }}</h3>
            @foreach($modules as $row)
                <div class="mb-2">
                    <div class="bo-bar__row"><span class="bo-bar__name">{{ $row['label'] }} ({{ $row['share'] }}%)</span><span class="bo-bar__amount {{ $row['is_loss'] ? 'bo-negative' : '' }}" title="{{ $row['net_title'] }}">{{ $row['net'] }}</span></div>
                    <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--{{ $row['tone'] }}" style="width: {{ $row['share'] }}%"></div></div>
                </div>
            @endforeach
        </div>
        <div class="bo-kpi">
            <h3 class="bo-panel__title mb-2">{{ $showsExpenses ? translate('Module earnings against expenses') : translate('Module earnings') }}</h3>
            @foreach($modules as $row)
                <div class="bo-finance-module">
                    <div class="bo-finance-module__name">{{ $row['label'] }}</div>
                    <div class="bo-finance-module__body">
                        <div class="bo-finance-module__bars">
                            <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--good" style="width: {{ $row['earnings_bar'] }}%"></div></div>
                            @if($showsExpenses)
                                <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--bad" style="width: {{ $row['expenses_bar'] }}%"></div></div>
                            @endif
                        </div>
                        <div class="bo-finance-module__values">
                            <span title="{{ $row['earnings_title'] }}">{{ translate('Earnings') }}: {{ $row['earnings'] }}</span>
                            @if($showsExpenses)
                                <span title="{{ $row['expenses_title'] }}">{{ translate('Expenses') }}: {{ $row['expenses'] }}</span>
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
        <div class="bo-kpi">
            <h3 class="bo-panel__title mb-2">{{ translate('Period comparison') }}</h3>
            <div class="bo-pl">
                <div><span class="bo-bar__meta">{{ translate('Current period net') }}</span><strong class="bo-text-{{ $comparison['current_tone'] }}" title="{{ $comparison['current_title'] }}">{{ $comparison['current'] }}</strong></div>
                <div><span class="bo-bar__meta">{{ translate('Previous period net') }}</span><strong title="{{ $comparison['previous_title'] }}">{{ $comparison['previous'] }}</strong></div>
                <div class="bo-pl__total"><span>{{ translate('Total growth') }}</span><span @if($comparison['growth_title']) title="{{ $comparison['growth_title'] }}" @endif>@include('admin-views.analytics.partials._growth-badge', ['growth' => $comparison['growth']])</span></div>
            </div>
        </div>
    </div>
    </div>
@endsection

@extends('admin-views.analytics.layout')

@section('title', translate('Financial Overview'))

@section('analytics-body')
    <div class="bo-finance">
    <div class="bo-section-label mb-1">{{ translate('Financial summary') }}</div>
    <div class="bo-section-caption">{{ translate('Earnings, expenses and profit') }}</div>
    <div class="bo-kpis bo-kpis--3-joined mb-3">
        <div class="bo-kpi">
            <div class="bo-panel__head mb-0"><span class="bo-kpi__label">{{ translate('Admin earnings') }}</span><a href="{{ route('admin.analytics.earnings-overview') }}" class="bo-section-link">{{ translate('Earnings') }} <i class="fi fi-rr-arrow-small-right"></i></a></div>
            <div class="bo-kpi__value bo-text-good" title="{{ $summary['earnings']['title'] }}">{{ $summary['earnings']['value'] }}</div>
            <div class="bo-kpi__compare">@include('admin-views.analytics.partials._growth-badge', ['growth' => $summary['earnings']['growth']])<span>{{ translate('Vs previous period') }}</span></div>
            <div class="bo-bar__track mt-2"><div class="bo-bar__fill bo-bar__fill--good" style="width: 100%"></div></div>
            <div class="bo-bar__meta">{{ translate('100% revenue base') }}</div>
        </div>
        <div class="bo-kpi">
            <div class="bo-panel__head mb-0"><span class="bo-kpi__label">{{ translate('Total expenses') }}</span><a href="{{ route('admin.analytics.expenses-overview') }}" class="bo-section-link">{{ translate('Expenses') }} <i class="fi fi-rr-arrow-small-right"></i></a></div>
            <div class="bo-kpi__value bo-negative" title="{{ $summary['expenses']['title'] }}">{{ $summary['expenses']['value'] }}</div>
            <div class="bo-kpi__compare">@include('admin-views.analytics.partials._growth-badge', ['growth' => $summary['expenses']['growth']])<span>{{ translate('Vs previous period') }}</span></div>
            <div class="bo-bar__track mt-2"><div class="bo-bar__fill bo-bar__fill--bad" style="width: {{ min($summary['expenses']['share'], 100) }}%"></div></div>
            <div class="bo-bar__meta">{{ translate(':percent% of earnings', ['percent' => $summary['expenses']['share']]) }}</div>
        </div>
        <div class="bo-kpi {{ $summary['profit']['negative'] ? 'bo-kpi--loss' : 'bo-kpi--profit' }}">
            <div class="bo-panel__head mb-0"><span class="bo-kpi__label">{{ translate('Net profit') }}</span><a href="{{ route('admin.analytics.profit-loss-overview') }}" class="bo-section-link">{{ translate('P&L') }} <i class="fi fi-rr-arrow-small-right"></i></a></div>
            <div class="bo-kpi__value {{ $summary['profit']['negative'] ? 'bo-negative' : '' }}" title="{{ $summary['profit']['title'] }}">{{ $summary['profit']['value'] }}</div>
            <div class="bo-kpi__compare">@include('admin-views.analytics.partials._growth-badge', ['growth' => $summary['profit']['growth']])<span>{{ translate('Vs previous period') }}</span></div>
            <div class="bo-bar__track mt-2"><div class="bo-bar__fill {{ $summary['profit']['negative'] ? 'bo-bar__fill--bad' : 'bo-bar__fill--good' }}" style="width: {{ min(abs($summary['profit']['margin']), 100) }}%"></div></div>
            <div class="bo-bar__meta">{{ translate(':percent% profit margin', ['percent' => $summary['profit']['margin']]) }}</div>
        </div>
    </div>
    <div class="bo-panel bo-finance-breakdown bo-finance-breakdown--compact mb-4">
        <div class="bo-section-label">{{ translate('Earnings breakdown') }}</div>
        <div class="bo-split">
            @foreach($split['parts'] as $part)
                @if($part['share'] > 0)
                    <div class="bo-split__part bo-split__part--{{ $part['tone'] }}" style="width: {{ $part['share'] }}%" title="{{ $part['label'] }} {{ $part['share'] }}%">{{ $part['share'] }}%</div>
                @endif
            @endforeach
        </div>
        <div class="bo-finance-breakdown__legend">
            @foreach($split['legend'] as $item)
                <span title="{{ $item['title'] }}"><span class="bo-dot {{ $item['dot'] ? 'bo-dot--'.$item['dot'] : '' }}"></span>{{ $item['label'] }}: {{ $item['value'] }} ({{ $item['share'] }}%)</span>
            @endforeach
            <span class="bo-finance-breakdown__total" title="{{ $split['total']['title'] }}">{{ $split['total']['label'] }} {{ $split['total']['value'] }}</span>
        </div>
    </div>

    @foreach([
        ['title' => translate('Earnings summary'), 'caption' => translate('Earnings performance and breakdown by source'), 'link' => [translate('Full earnings report'), route('admin.analytics.earnings-overview')], 'card' => translate('Admin earnings'), 'value' => $summary['earnings'], 'tone' => 'good', 'list' => translate('Earnings breakdown by source'), 'rows' => $earningSources, 'fill' => 'good', 'key' => 'earnings'],
        ['title' => translate('Expense summary'), 'caption' => translate('Expense activity and breakdown by type'), 'link' => [translate('Full expenses report'), route('admin.analytics.expenses-overview')], 'card' => translate('Total expenses'), 'value' => $summary['expenses'], 'tone' => 'bad', 'list' => translate('Expense breakdown by type'), 'rows' => $expenseTypes, 'fill' => 'bad', 'key' => 'expenses'],
    ] as $block)
        <div class="bo-panel__head mb-2">
            <div>
                <div class="bo-section-label mb-1">{{ $block['title'] }}</div>
                <div class="bo-section-caption mb-0 mt-0">{{ $block['caption'] }}</div>
            </div>
            <a href="{{ $block['link'][1] }}" class="bo-section-link">{{ $block['link'][0] }} <i class="fi fi-rr-arrow-small-right"></i></a>
        </div>
        <div class="row gx-3 bo-row-gap">
            <div class="col-lg-4">
                <div class="bo-panel">
                    <div class="bo-kpi__label">{{ $block['card'] }}</div>
                    <div class="bo-kpi__value {{ $block['tone'] === 'good' ? 'bo-text-good' : 'bo-negative' }} my-2" title="{{ $block['value']['title'] }}">{{ $block['value']['value'] }}</div>
                    <div class="bo-kpi__compare">@include('admin-views.analytics.partials._growth-badge', ['growth' => $block['value']['growth']])<span>{{ translate('Vs previous period') }}</span></div>
                    <div class="bo-portfolio__split mt-3">
                        <div><span class="bo-bar__meta">{{ translate('This period') }}</span><strong class="{{ $block['tone'] === 'good' ? 'bo-text-good' : 'bo-negative' }}" title="{{ $windows['current'][$block['key'].'_title'] }}">{{ $windows['current'][$block['key']] }}</strong></div>
                        <div><span class="bo-bar__meta">{{ $filters['previous_label'] }}</span><strong title="{{ $windows['previous'][$block['key'].'_title'] }}">{{ $windows['previous'][$block['key']] }}</strong></div>
                    </div>
                </div>
            </div>
            <div class="col-lg-8">
                <div class="bo-panel">
                    <div class="bo-panel__head"><h3 class="bo-panel__title">{{ $block['list'] }}</h3></div>
                    @if(count($block['rows']))
                        <div class="bo-bars">
                            @foreach($block['rows'] as $row)
                                <div>
                                    <div class="bo-bar__row">
                                        <span class="bo-bar__name">{{ $row['label'] }}</span>
                                        <span class="bo-bar__meta">{{ $row['share'] }}%</span>
                                        <span class="bo-bar__amount" title="{{ $row['title'] }}">{{ $row['value'] }}</span>
                                    </div>
                                    <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--{{ $block['fill'] }}" style="width: {{ $row['share'] }}%"></div></div>
                                </div>
                            @endforeach
                        </div>
                    @else
                        <div class="bo-empty">{{ translate('Nothing recorded in this period') }}</div>
                    @endif
                </div>
            </div>
        </div>
    @endforeach

    <div class="bo-section-label mb-1">{{ translate('Profit / loss summary') }}</div>
    <div class="bo-section-caption">{{ translate('Net profitability, this period against the previous period') }}</div>
    <div class="row gx-3 bo-row-gap">
        @foreach($windows as $key => $window)
            <div class="col-lg-6">
                <div class="bo-panel bo-finance-pl {{ $key === 'current' ? ($window['negative'] ? 'bo-tint-bad' : 'bo-tint-good') : '' }}">
                    <div class="bo-kpi__label">{{ translate('Net profit') }} · {{ $key === 'current' ? $filters['current_label'] : $previousLabel }}</div>
                    <div class="bo-kpi__value {{ $window['negative'] ? 'bo-negative' : ($key === 'current' ? 'bo-text-good' : '') }}" title="{{ $window['profit_title'] }}">{{ $window['profit'] }}</div>
                    @if($key === 'current')
                        <div class="bo-kpi__compare">@include('admin-views.analytics.partials._growth-badge', ['growth' => $summary['profit']['growth']])<span>{{ translate('Vs previous period') }}</span></div>
                    @endif
                    <div class="bo-pl">
                        <div><span>{{ translate('Earnings') }}</span><span class="{{ $key === 'current' ? 'bo-text-good' : '' }}" title="{{ $window['earnings_title'] }}">{{ $window['earnings'] }}</span></div>
                        <div><span>{{ translate('Expenses') }}</span><span class="{{ $key === 'current' ? 'bo-negative' : '' }}" title="{{ $window['expenses_title'] }}">− {{ $window['expenses'] }}</span></div>
                        <div class="bo-pl__total"><span>{{ translate('Net profit') }}</span><span title="{{ $window['profit_title'] }}">{{ $window['profit'] }}</span></div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="bo-card bo-trend">
        <div class="bo-panel__head mb-0">
            <div>
                <div class="bo-section-label mb-1">{{ translate('Financial trends') }}</div>
                <div class="bo-section-caption mb-0 mt-0">{{ translate('Earnings, expenses and profit / loss movement over time') }}</div>
            </div>
            @if($filters['has_interval_choice'])
                <div class="bo-segmented" role="group" aria-label="{{ translate('Interval') }}">
                    @foreach($filters['intervals'] as $value => $label)
                        <button type="button" class="{{ $filters['interval'] === $value ? 'active' : '' }}" data-report-interval-button="{{ $value }}">{{ $label }}</button>
                    @endforeach
                </div>
            @endif
        </div>
        @if($trend['available'])
            <div id="financial-trend-chart" class="bo-trend__chart mt-3" data-report-chart="{{ json_encode($trend['chart']) }}"></div>
        @else
            <div class="bo-empty">{{ translate('The trend appears once the ledger covers this period. Totals above use the existing earning and expense reports.') }}</div>
        @endif
    </div>
    </div>
@endsection

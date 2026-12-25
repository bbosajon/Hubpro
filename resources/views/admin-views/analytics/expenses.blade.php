@extends('admin-views.analytics.layout')

@section('title', translate('Expenses'))

@section('analytics-body')
    <div class="bo-finance">
    <div class="bo-section-label mb-1">{{ translate('Expense breakdown') }}</div>
    <div class="bo-section-caption">{{ translate('Expense distribution by source and module') }}</div>
    <div class="row gx-3 bo-row-gap">
        <div class="col-lg-5">
            <div class="bo-panel">
                <div class="bo-kpi__label">{{ translate('Total expenses') }}</div>
                <div class="bo-kpi__value my-2" title="{{ $total['title'] }}">{{ $total['value'] }}</div>
                <div class="bo-kpi__compare">@include('admin-views.analytics.partials._growth-badge', ['growth' => $total['growth']])<span title="{{ $total['previous_title'] }}">{{ translate('Prev. period') }} {{ $total['previous'] }}</span></div>
            </div>
        </div>
        <div class="col-lg-7">
            <div class="bo-panel">
                <div class="bo-panel__head"><h3 class="bo-panel__title">{{ translate('Expense breakdown by source') }}</h3></div>
                @forelse($byType as $row)
                    <div class="mb-3">
                        <div class="bo-bar__row"><span class="bo-bar__name">{{ $row['label'] }}</span><span class="bo-bar__meta">{{ $row['share'] }}%</span><span class="bo-bar__amount" title="{{ $row['title'] }}">{{ $row['value'] }}</span></div>
                        <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--retail" style="width: {{ $row['share'] }}%"></div></div>
                    </div>
                @empty
                    <div class="bo-empty">{{ translate('No expenses in this period') }}</div>
                @endforelse
            </div>
        </div>
    </div>
    <div class="bo-section-label mb-1">{{ translate('Expense comparison') }}</div>
    <div class="bo-section-caption">{{ translate('Expense values and distribution analysis') }}</div>
    <div class="bo-kpis bo-kpis--3 mb-4">
        @foreach([['title' => translate('By type'), 'rows' => $byType, 'tone' => 'retail'], ['title' => translate('By module'), 'rows' => $byModule, 'tone' => 'pending']] as $block)
            <div class="bo-kpi">
                <h3 class="bo-panel__title mb-2">{{ $block['title'] }}</h3>
                @forelse($block['rows'] as $row)
                    <div class="mb-2">
                        <div class="bo-bar__row"><span class="bo-bar__name">{{ $row['label'] }}</span><span class="bo-bar__amount" title="{{ $row['title'] }}">{{ $row['share'] }}% ({{ $row['value'] }})</span></div>
                        <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--{{ $block['tone'] }}" style="width: {{ $row['share'] }}%"></div></div>
                    </div>
                @empty
                    <div class="bo-empty">{{ translate('No expenses in this period') }}</div>
                @endforelse
            </div>
        @endforeach
        <div class="bo-kpi">
            <h3 class="bo-panel__title mb-2">{{ translate('Period comparison') }}</h3>
            <div class="bo-pl">
                <div><span class="bo-bar__meta">{{ $filters['current_label'] }}</span><strong title="{{ $comparison['current_title'] }}">{{ $comparison['current'] }}</strong></div>
                <div><span class="bo-bar__meta">{{ $filters['previous_label'] }}</span><strong title="{{ $comparison['previous_title'] }}">{{ $comparison['previous'] }}</strong></div>
                <div class="bo-pl__total"><span>{{ translate('Total growth') }}</span><span @if($comparison['growth_title']) title="{{ $comparison['growth_title'] }}" @endif>@include('admin-views.analytics.partials._growth-badge', ['growth' => $comparison['growth']])</span></div>
            </div>
        </div>
    </div>
    <div class="bo-card bo-trend">
        <div class="bo-panel__head mb-0">
            <div>
                <h3 class="bo-panel__title">{{ translate('Expense trend') }}</h3>
                <div class="bo-bar__meta">{{ translate('Expense movement over time') }}</div>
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
            <div id="expense-trend-chart" class="bo-trend__chart mt-2" data-report-chart="{{ json_encode($trend['chart']) }}"></div>
        @else
            <div class="bo-empty">{{ translate('The trend appears once the ledger covers this period. Totals above use the existing expense report.') }}</div>
        @endif
    </div>
    <div class="bo-panel">
        <div class="bo-panel__head">
            <h3 class="bo-panel__title">{{ translate('Expense details') }}</h3>
            @if($lines)
                <form method="GET" action="{{ $filterUrl }}" class="bo-search">
                    @foreach(request()->except(['search', 'page']) as $key => $value)
                        <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                    @endforeach
                    <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="{{ translate('Search by source ID') }}" aria-label="{{ translate('Search by source ID') }}">
                </form>
            @endif
        </div>
        @if(count($lineRows))
            <div class="bo-table-wrap">
                <table class="bo-table">
                    <thead>
                    <tr>
                        <th>{{ translate('Date') }}</th>
                        <th>{{ translate('Source') }}</th>
                        <th>{{ translate('Module') }}</th>
                        <th>{{ translate('Activity') }}</th>
                        <th>{{ translate('Expense type') }}</th>
                        <th class="text-end">{{ translate('Amount') }}</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($lineRows as $row)
                        <tr>
                            <td>{{ $row['date'] }}</td>
                            <td>@if($row['url'])<a href="{{ $row['url'] }}">{{ $row['source'] }}</a>@else{{ $row['source'] }}@endif</td>
                            <td>{{ $row['module_label'] }}</td>
                            <td>{{ $row['activity'] }}</td>
                            <td>{{ $row['type'] }}<div class="bo-bar__meta">{{ $row['detail'] }}</div></td>
                            <td class="text-end font-weight-bold">{{ $row['amount'] }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <div class="bo-table-footer">
                <span>{{ (isSingularCount($lines->total()) ? translate(':from–:to of :total entry', ['from' => $lines->firstItem(), 'to' => $lines->lastItem(), 'total' => $lines->total()]) : translate(':from–:to of :total entries', ['from' => $lines->firstItem(), 'to' => $lines->lastItem(), 'total' => $lines->total()])) }}</span>
                {{ $lines->links() }}
            </div>
        @elseif($lines)
            @include('admin-views.analytics.partials._empty-list', ['message' => translate('No expenses in this period')])
        @else
            <div class="bo-empty">{{ translate('Expense lines appear once the ledger covers this period.') }}</div>
        @endif
    </div>
    </div>
@endsection

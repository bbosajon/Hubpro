@extends('admin-views.analytics.layout')

@section('title', translate('Module Performance'))

@section('analytics-body')
    <div class="bo-section-label mb-1">{{ translate('Module performance summary') }}</div>
    <div class="bo-section-caption">{{ translate('Sales are order amounts, plus winning bids for auction') }}</div>
    <div class="bo-kpis {{ $summary['is_active_shown'] ? 'bo-kpis--3-joined' : 'bo-kpis--2-joined' }} bo-module-summary mb-3">
        <div class="bo-kpi">
            <div class="bo-kpi__label">{{ translate('Total sales') }}</div>
            <div class="bo-kpi__value" title="{{ $summary['full_sales'] }}">{{ $summary['sales'] }}</div>
            <div class="bo-kpi__compare">@include('admin-views.analytics.partials._growth-badge', ['growth' => $summary['sales_growth']])<span>{{ translate('Vs previous period') }}</span></div>
            <div class="bo-module-summary__track"><span class="bo-module-summary__fill" style="width: {{ $summary['sales_bar'] }}%"></span></div>
            <div class="bo-module-summary__meta" title="{{ $summary['full_previous_sales'] }}">{{ $summary['previous_sales'] }}</div>
        </div>
        <div class="bo-kpi bo-module-summary__orders">
            <div class="bo-kpi__label">{{ translate('Total orders') }}</div>
            <div class="bo-kpi__value" title="{{ $summary['full_orders'] }}">{{ $summary['orders'] }}</div>
            <div class="bo-kpi__compare">{{ $summary['orders_note'] }}</div>
            <div class="bo-module-summary__track"><span class="bo-module-summary__fill" style="width: {{ $summary['orders_bar'] }}%"></span></div>
            @if($summary['leader'])
                <div class="bo-module-summary__meta" title="{{ $summary['full_leader'] }}">{{ $summary['leader'] }}</div>
            @endif
        </div>
        @if($summary['is_active_shown'])
            <div class="bo-kpi bo-module-summary__modules">
                <div class="bo-kpi__label">{{ translate('Active modules') }}</div>
                <div class="bo-kpi__value">{{ $summary['active'] }}</div>
                <div class="bo-kpi__compare">{{ translate('Of :count available modules', ['count' => $summary['available']]) }}</div>
                <div class="bo-module-summary__pills">
                    @foreach($summary['active_labels'] as $item)
                        <span class="bo-module-summary__pill bo-module-summary__pill--{{ $item['key'] }}">{{ $item['label'] }}</span>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
    <div class="bo-panel bo-mix mb-4">
        <div class="bo-section-label">{{ translate('Sales share by module') }}</div>
        <div class="bo-split">
            @foreach($rows as $row)
                @if($row['share'] > 0)
                    <div class="bo-split__part bo-bar__fill--{{ $row['key'] }}" style="width: {{ $row['share'] }}%">{{ $row['share'] >= 8 ? $row['label'] : '' }}</div>
                @endif
            @endforeach
        </div>
        <div class="bo-mix__legend">
            @foreach($rows as $row)
                <span><span class="bo-mix__swatch bo-bar__fill--{{ $row['key'] }}"></span>{{ $row['label'] }} {{ $row['share'] }}%</span>
            @endforeach
        </div>
    </div>
    <div class="bo-section-label mb-1">{{ translate('Module comparison') }}</div>
    <div class="bo-section-caption">{{ translate('Sales ranking and change against the previous period') }}</div>
    <div class="row bo-row-gap">
        <div class="col-lg-5">
            <div class="bo-panel">
                <h3 class="bo-panel__title">{{ translate('Sales ranking') }}</h3>
                <div class="bo-module-rank">
                    @foreach($rows as $row)
                        <div class="bo-module-rank__row">
                            <span class="bo-module-rank__position">#{{ $row['rank'] }}</span>
                            <span class="bo-module-rank__dot bo-bar__fill--{{ $row['key'] }}"></span>
                            <span class="bo-module-rank__name">{{ $row['label'] }}</span>
                            <strong class="bo-module-rank__sales" title="{{ $row['full_sales'] }}">{{ $row['sales'] }}</strong>
                            @include('admin-views.analytics.partials._growth-badge', ['growth' => $row['growth']])
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
        <div class="col-lg-7">
            <div class="bo-panel">
                <h3 class="bo-panel__title">{{ translate('Sales against the previous period') }}</h3>
                <div class="bo-module-versus">
                    @foreach($rows as $row)
                        <div class="bo-module-versus__item">
                            <div class="bo-module-versus__head"><span class="bo-module-versus__name"><span class="bo-module-rank__dot bo-module-versus__dot bo-bar__fill--{{ $row['key'] }}"></span>{{ $row['label'] }}</span>@include('admin-views.analytics.partials._growth-badge', ['growth' => $row['growth']])</div>
                            <div class="bo-module-versus__row"><span class="bo-module-versus__label">{{ translate('This') }}</span><span class="bo-bar__track"><span class="bo-bar__fill bo-bar__fill--{{ $row['key'] }} d-block" style="width: {{ $row['bar'] }}%"></span></span><strong class="bo-module-versus__value" title="{{ $row['full_sales'] }}">{{ $row['sales'] }}</strong></div>
                            <div class="bo-module-versus__row"><span class="bo-module-versus__label">{{ translate('Prev.') }}</span><span class="bo-bar__track"><span class="bo-bar__fill bo-module-versus__previous d-block" style="width: {{ $row['previous_bar'] }}%"></span></span><span class="bo-module-versus__value bo-module-versus__value--previous" title="{{ $row['full_previous_sales'] }}">{{ $row['previous_sales'] }}</span></div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </div>
    <div class="bo-card bo-trend">
        <div class="bo-panel__head mb-0">
            <div>
                <div class="bo-section-label mb-1">{{ translate('Module performance trend') }}</div>
                <div class="bo-section-caption mb-0 mt-0">{{ $hasAuction ? translate('Retail and wholesale sales over time; auction appears in the totals only') : translate('Sales by module over time') }}</div>
            </div>
            @if($filters['has_interval_choice'])
                <div class="bo-segmented" role="group" aria-label="{{ translate('Interval') }}">
                    @foreach($filters['intervals'] as $value => $label)
                        <button type="button" class="{{ $filters['interval'] === $value ? 'active' : '' }}" data-report-interval-button="{{ $value }}">{{ $label }}</button>
                    @endforeach
                </div>
            @endif
        </div>
        <div id="module-trend-chart" class="bo-trend__chart mt-3" data-report-chart="{{ json_encode($trend) }}"></div>
    </div>
    <div class="bo-panel">
        <div class="bo-section-label mb-1">{{ translate('Module details') }}</div>
        <div class="bo-section-caption">{{ translate('Active vendors are vendors with an order in the module this period') }}</div>
        <div class="bo-table-wrap">
            <table class="bo-table">
                <thead>
                <tr>
                    <th>{{ translate('Module') }}</th>
                    <th class="text-end">{{ translate('Orders') }}</th>
                    <th class="text-end">{{ translate('Sales') }}</th>
                    <th class="text-end">{{ translate('Previous sales') }}</th>
                    <th>{{ translate('Change') }}</th>
                    <th class="text-end">{{ translate('Active vendors') }}</th>
                    <th class="text-end">{{ translate('Active products') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach($rows as $row)
                    <tr>
                        <td class="font-weight-bold"><span class="bo-dot bo-bar__fill--{{ $row['key'] }}"></span>{{ $row['label'] }}</td>
                        <td class="text-end bo-text-blue font-weight-bold" title="{{ $row['full_orders'] }}">{{ $row['orders'] }}</td>
                        <td class="text-end font-weight-bold" title="{{ $row['full_sales'] }}">{{ $row['sales'] }}</td>
                        <td class="text-end bo-bar__meta" title="{{ $row['full_previous_sales'] }}">{{ $row['previous_sales'] }}</td>
                        <td>@include('admin-views.analytics.partials._growth-badge', ['growth' => $row['growth']])</td>
                        <td class="text-end" @if($row['full_vendors']) title="{{ $row['full_vendors'] }}" @endif>{{ $row['vendors'] }}</td>
                        <td class="text-end" @if($row['full_products']) title="{{ $row['full_products'] }}" @endif>{{ $row['products'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
@endsection

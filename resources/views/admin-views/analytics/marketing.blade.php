@extends('admin-views.analytics.layout')

@section('title', translate('Marketing Overview'))

@section('analytics-body')
<div class="bo-mkt">
    <div class="bo-section-label mb-1">{{ translate('Marketing KPIs') }}</div>
    <div class="bo-section-caption">{{ translate('Overall marketing activities and performance') }}</div>
    <div class="bo-kpis bo-kpis--split bo-kpis--{{ count($kpis) === 4 ? 4 : 5 }} mb-4">
        @foreach($kpis as $card)
            <div class="bo-kpi">
                <div class="bo-kpi__label">{{ $card['label'] }}</div>
                <div class="bo-kpi__value bo-text-{{ $card['tone'] }}" @if(!empty($card['full_value'])) title="{{ $card['full_value'] }}" @endif>{{ $card['value'] }}</div>
                <div class="bo-kpi__compare">
                    @if($card['growth'])
                        @include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])
                        @isset($card['previous'])
                            <span>{{ $filters['previous_label'] }} {{ $card['previous'] }}</span>
                        @else
                            <span>{{ translate('Vs previous period') }}</span>
                        @endisset
                    @else
                        <span class="bo-growth bo-growth--info">{{ $card['note'] }}</span>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
    <div class="bo-section-label mb-1">{{ translate('Promotion summary') }}</div>
    <div class="bo-section-caption">{{ translate('Promotional activity breakdown and transactional usage') }}</div>
    <div class="row bo-row-gap">
        <div class="col-lg-7">
            <div class="bo-panel bo-mkt-usage">
                <div class="bo-mkt-usage__head">
                    <h3 class="bo-panel__title">{{ translate('Promotion usage') }}</h3>
                    <div class="bo-mkt-usage__total">
                        <div class="bo-mkt-usage__value-row"><span class="bo-mkt-usage__value">{{ $usage['redemptions'] }}</span>@include('admin-views.analytics.partials._growth-badge', ['growth' => $usage['growth']])</div>
                        <div class="bo-mkt-usage__caption">{{ translate('Total redemptions') }}</div>
                    </div>
                </div>
                <div class="bo-mkt-usage__states">
                    <span><span class="bo-mkt-dot bo-mkt-dot--active"></span>{{ translate('Active') }} {{ $usage['active'] }}</span>
                    <span><span class="bo-mkt-dot bo-mkt-dot--scheduled"></span>{{ translate('Scheduled') }} {{ $usage['scheduled'] }}</span>
                    <span><span class="bo-mkt-dot"></span>{{ translate('Ended') }} {{ $usage['ended'] }}</span>
                </div>
                <div class="bo-mkt-usage__types">
                    @foreach($usage['types'] as $type)
                        <div class="bo-mkt-usage__type">
                            <span class="bo-mkt-usage__type-name">{{ $type['label'] }}</span>
                            <div class="bo-mkt-usage__bar">
                                <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--{{ $type['tone'] }}" style="width: {{ $type['share'] }}%"></div></div>
                                <span class="bo-mkt-usage__share">{{ $type['share'] }}%</span>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="bo-mkt-stack">
                <div class="bo-panel bo-mkt-performance">
                    <h3 class="bo-panel__title">{{ translate('Promotional performance') }}</h3>
                    <div class="bo-mkt-performance__rows">
                        @foreach($performance as $row)
                            <div class="bo-mkt-performance__row">
                                <div class="bo-mkt-performance__left">
                                    <i class="fi fi-rr-star bo-text-{{ $row['tone'] }}"></i>
                                    <div class="bo-mkt-performance__title"><span>{{ $row['label'] }}</span>@include('admin-views.analytics.partials._growth-badge', ['growth' => $row['growth']])</div>
                                </div>
                                <div class="bo-mkt-performance__right"><strong @if(!empty($row['full_value'])) title="{{ $row['full_value'] }}" @endif>{{ $row['value'] }}</strong><span>{{ $row['unit'] }}</span></div>
                            </div>
                        @endforeach
                    </div>
                </div>
                <div class="bo-mkt-links">
                    <div class="bo-mkt-links__title">{{ translate('Quick navigation') }}</div>
                    <div class="bo-mkt-links__list">
                        <a href="{{ route('admin.analytics.promotional-deals', request()->query()) }}">{{ translate('Promotional deals') }} →</a>
                        <span class="bo-mkt-links__sep">·</span>
                        <a href="{{ route('admin.analytics.coupon-performance', request()->query()) }}">{{ translate('Coupon performance') }} →</a>
                        <span class="bo-mkt-links__sep">·</span>
                        <a href="{{ route('admin.analytics.discount-performance', request()->query()) }}">{{ translate('Discount performance') }} →</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
    @if($campaigns)
        <div class="bo-section-label mb-1">{{ translate('Campaign summary') }}</div>
        <div class="bo-section-caption">{{ translate('Campaign activity and available performance data') }}</div>
        <div class="bo-panel bo-mkt-campaign mb-4">
            <h3 class="bo-panel__title">{{ translate('Campaign activity and performance') }}</h3>
            <div class="bo-mkt-campaign__body">
                <div class="bo-mkt-campaign__box">
                    <div class="bo-mkt-campaign__title">{{ translate('Campaign activity') }}</div>
                    <div class="bo-mkt-campaign__list">
                        <div class="bo-mkt-campaign__row"><span><span class="bo-mkt-dot bo-mkt-dot--lg bo-mkt-dot--active"></span>{{ translate('Active') }}</span><strong class="bo-mkt-campaign__count bo-mkt-tone--active">{{ $campaigns['active'] }}</strong></div>
                        <div class="bo-mkt-campaign__row"><span><span class="bo-mkt-dot bo-mkt-dot--lg bo-mkt-dot--scheduled"></span>{{ translate('Scheduled') }}</span><strong class="bo-mkt-campaign__count bo-mkt-tone--scheduled">{{ $campaigns['scheduled'] }}</strong></div>
                        <div class="bo-mkt-campaign__row"><span><span class="bo-mkt-dot bo-mkt-dot--lg bo-mkt-dot--ended"></span>{{ translate('Completed') }}</span><strong class="bo-mkt-campaign__count bo-mkt-tone--ended">{{ $campaigns['completed'] }}</strong></div>
                    </div>
                    <div class="bo-mkt-campaign__total"><span>{{ translate('Total campaigns') }}</span><strong>{{ $campaigns['total'] }}</strong></div>
                </div>
                <div class="bo-mkt-campaign__box">
                    <div class="bo-mkt-campaign__head">
                        <div class="bo-mkt-campaign__title">{{ translate('Wholesale campaign summary') }}</div>
                        @include('admin-views.analytics.partials._growth-badge', ['growth' => $campaigns['growth']])
                    </div>
                    <div class="bo-mkt-campaign__list">
                        <div class="bo-mkt-campaign__row"><span><span class="bo-mkt-dot bo-mkt-dot--scheduled"></span>{{ translate('Campaign orders') }}</span><strong class="bo-mkt-campaign__metric">{{ $campaigns['orders'] }}</strong></div>
                        <div class="bo-mkt-campaign__row"><span><span class="bo-mkt-dot bo-mkt-dot--active"></span>{{ translate('Campaign sales') }}</span><strong class="bo-mkt-campaign__metric bo-mkt-tone--primary" title="{{ $campaigns['full_sales'] }}">{{ $campaigns['sales'] }}</strong></div>
                    </div>
                    <div class="bo-mkt-campaign__note">{{ translate('Orders and sales count only order lines saved with a campaign') }}</div>
                </div>
            </div>
        </div>
    @endif
    <div class="bo-section-label mb-1">{{ translate('Marketing trends') }}</div>
    <div class="bo-section-caption">{{ translate('Performance changes and marketing activity over time') }}</div>
    <div class="bo-card bo-trend">
        <div class="bo-trend__head">
            <div class="bo-trend__intro">
                <h3 class="bo-panel__title mb-1">{{ translate('Marketing activity and sales trends') }}</h3>
            </div>
            <div class="bo-trend__headline">
                <div class="bo-section-label mb-1" data-chart-title="marketing-trend-chart">{{ $trend['tabs']['sales'] }}</div>
                <div class="bo-trend__value" data-chart-value="marketing-trend-chart" @if($trend['headline']['sales']['title']) title="{{ $trend['headline']['sales']['title'] }}" @endif>{{ $trend['headline']['sales']['value'] }}</div>
                <div class="bo-kpi__compare" data-chart-growth="marketing-trend-chart">
                    @include('admin-views.analytics.partials._growth-badge', ['growth' => $trend['headline']['sales']['growth']])
                    <span>{{ translate('Vs previous period') }}</span>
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
                        <button type="button" role="tab" class="bo-tab {{ $key === 'sales' ? 'active' : '' }}" data-chart-tab="{{ $key }}" data-chart-target="marketing-trend-chart" aria-selected="{{ $key === 'sales' ? 'true' : 'false' }}">{{ $label }}</button>
                    @endforeach
                </div>
            </div>
        </div>
        <div id="marketing-trend-chart" class="bo-trend__chart" data-report-chart="{{ json_encode($trend) }}"></div>
        <div class="bo-trend__links bo-trend__links--split">
            <div class="bo-trend__legend">
                <span class="bo-legend bo-legend--current">{{ $filters['current_label'] }}</span>
            </div>
            <div class="bo-trend__investigate">
                <span>{{ translate('Investigate further') }}:</span>
                <a href="{{ route('admin.analytics.sales-overview', request()->query()) }}">{{ translate('Sales overview') }} →</a>
                <span class="bo-mkt-links__sep">·</span>
                <a href="{{ route('admin.analytics.order-overview', request()->query()) }}">{{ translate('Order overview') }} →</a>
            </div>
        </div>
    </div>
</div>
@endsection

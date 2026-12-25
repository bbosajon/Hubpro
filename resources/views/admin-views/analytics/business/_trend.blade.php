<div class="bo-card bo-trend">
    <div class="bo-trend__head">
        <div class="bo-trend__intro">
            <div class="bo-section-label mb-1">{{ translate('Business trends') }}</div>
            <p class="bo-trend__text">{{ translate('Track how each major metric changes over time') }}</p>
        </div>
        <div class="bo-trend__headline">
            <div class="bo-section-label mb-1" data-chart-title="business-trend-chart">{{ $trend['tabs']['sales'] }}</div>
            <div class="bo-trend__value" data-chart-value="business-trend-chart" @if($trend['headline']['sales']['title']) title="{{ $trend['headline']['sales']['title'] }}" @endif>{{ $trend['headline']['sales']['value'] }}</div>
            <div class="bo-kpi__compare" data-chart-growth="business-trend-chart">
                @include('admin-views.analytics.partials._growth-badge', ['growth' => $trend['headline']['sales']['growth']])
                <span>{{ translate('Vs previous period') }}</span>
            </div>
        </div>
        <div class="bo-trend__controls">
            @if($filters['has_interval_choice'])
                <select class="form-select bo-select" data-report-interval aria-label="{{ translate('Interval') }}">
                    @foreach($filters['intervals'] as $value => $label)
                        <option value="{{ $value }}" {{ $filters['interval'] === $value ? 'selected' : '' }}>{{ $label }}</option>
                    @endforeach
                </select>
            @endif
            <div class="bo-tabs" role="tablist" aria-label="{{ translate('Metric') }}">
                @foreach($trend['tabs'] as $key => $label)
                    @if(in_array($key, ['sales', 'orders']) || $trend['money_tabs_available'])
                        <button type="button" role="tab" class="bo-tab {{ $key === 'sales' ? 'active' : '' }}" data-chart-tab="{{ $key }}" data-chart-target="business-trend-chart" aria-selected="{{ $key === 'sales' ? 'true' : 'false' }}">{{ $label }}</button>
                    @else
                        <button type="button" class="bo-tab" disabled title="{{ translate('Available once the ledger covers this period') }}">{{ $label }}</button>
                    @endif
                @endforeach
            </div>
        </div>
    </div>
    <div class="bo-trend__legend">
        <span class="bo-legend bo-legend--current">{{ $filters['current_label'] }}</span>
    </div>
    <div id="business-trend-chart" class="bo-trend__chart" data-report-chart="{{ json_encode($trend['chart']) }}"></div>
    <div class="bo-trend__links">
        <span>{{ translate('Investigate further') }}:</span>
        @foreach($kpis as $kpi)
            @if(in_array($kpi['key'], ['sales', 'orders', 'earnings', 'profit']))
                <a href="{{ $kpi['link_url'] }}">{{ $kpi['link_label'] }} <i class="fi fi-rr-arrow-small-right"></i></a>
            @endif
        @endforeach
    </div>
</div>

<div class="bo-card bo-trend">
    <div class="bo-trend__head">
        <div class="bo-trend__intro">
            <div class="bo-section-label mb-1">{{ translate('Store trend') }}</div>
            <p class="bo-trend__text">{{ translate('Sales, orders and earnings over time') }}</p>
        </div>
        <div class="bo-trend__headline">
            <div class="bo-section-label mb-1" data-chart-title="store-trend-chart">{{ $trend['tabs']['sales'] }}</div>
            <div class="bo-trend__value" data-chart-value="store-trend-chart" @if($trend['headline']['sales']['title']) title="{{ $trend['headline']['sales']['title'] }}" @endif>{{ $trend['headline']['sales']['value'] }}</div>
            <div class="bo-kpi__compare" data-chart-growth="store-trend-chart">
                @include('admin-views.analytics.partials._growth-badge', ['growth' => $trend['headline']['sales']['growth']])
                <span>{{ translate('Vs previous period') }}</span>
            </div>
        </div>
        <div class="bo-trend__controls">
            @if($filters['has_interval_choice'])
                <select class="form-control bo-select" data-report-interval aria-label="{{ translate('Interval') }}">
                    @foreach($filters['intervals'] as $value => $label)
                        <option value="{{ $value }}" {{ $filters['interval'] === $value ? 'selected' : '' }}>{{ $label }}</option>
                    @endforeach
                </select>
            @endif
            <div class="bo-tabs" role="tablist" aria-label="{{ translate('Metric') }}">
                @foreach($trend['tabs'] as $key => $label)
                    <button type="button" role="tab" class="bo-tab {{ $key === 'sales' ? 'active' : '' }}" data-chart-tab="{{ $key }}" data-chart-target="store-trend-chart" aria-selected="{{ $key === 'sales' ? 'true' : 'false' }}">{{ $label }}</button>
                @endforeach
            </div>
        </div>
    </div>
    <div class="bo-trend__legend">
        <span class="bo-legend bo-legend--current">{{ $filters['current_label'] }}</span>
    </div>
    <div id="store-trend-chart" class="bo-trend__chart" data-report-chart="{{ json_encode($trend['chart']) }}"></div>
    <div class="bo-trend__links">
        <span>{{ translate('Investigate further') }}:</span>
        <a href="{{ route('vendor.analytics.sales') }}">{{ translate('Sales') }} <i class="fi fi-rr-arrow-small-right"></i></a>
        <a href="{{ route('vendor.analytics.orders') }}">{{ translate('Orders') }} <i class="fi fi-rr-arrow-small-right"></i></a>
        <a href="{{ route('vendor.analytics.earnings') }}">{{ translate('My earnings') }} <i class="fi fi-rr-arrow-small-right"></i></a>
        <a href="{{ route('vendor.analytics.stock-health') }}">{{ translate('Stock health') }} <i class="fi fi-rr-arrow-small-right"></i></a>
    </div>
</div>

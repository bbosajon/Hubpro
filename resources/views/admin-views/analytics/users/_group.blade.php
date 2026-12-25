<div class="bo-section-label mb-1">{{ $group['title'] }}</div>
<div class="bo-section-caption">{{ $group['caption'] }}</div>
<div class="bo-panel mb-4">
    <div class="bo-kpis bo-kpis--3 mb-3">
        <div class="bo-kpi bo-kpi--flat">
            <div class="bo-kpi__label">{{ $group['total'] }}</div>
            <div class="bo-kpi__value bo-kpi__value--sm">{{ $group['total_value'] }}</div>
        </div>
        <div class="bo-kpi bo-kpi--flat">
            <div class="bo-kpi__label">{{ $group['new'] }}</div>
            <div class="bo-kpi__value bo-kpi__value--sm">{{ $group['new_value'] }}</div>
            <div class="bo-kpi__compare">
                @include('admin-views.analytics.partials._growth-badge', ['growth' => $group['new_growth']])
                <span>{{ translate('Vs previous period') }}</span>
            </div>
        </div>
        <div class="bo-kpi bo-kpi--flat bo-tint-{{ $group['tone'] }}">
            <div class="bo-kpi__label bo-text-{{ $group['tone'] }}">{{ $group['active'] }}</div>
            <div class="bo-kpi__value bo-kpi__value--sm bo-text-{{ $group['tone'] }}">{{ $group['active_value'] }}</div>
            <div class="bo-bar__meta">{{ $group['active_share'] }}</div>
        </div>
    </div>
    <div class="bo-panel__head mb-1">
        <div>
            <h3 class="bo-panel__title">{{ $group['trend'] }}</h3>
        </div>
        @if($filters['has_interval_choice'])
            <div class="bo-segmented" role="group" aria-label="{{ translate('Interval') }}">
                @foreach($filters['intervals'] as $value => $label)
                    <button type="button" class="{{ $filters['interval'] === $value ? 'active' : '' }}" data-report-interval-button="{{ $value }}">{{ $label }}</button>
                @endforeach
            </div>
        @endif
    </div>
    <div id="{{ $group['key'] }}-signup-chart" data-chart-height="220" data-report-chart="{{ json_encode($group['chart']) }}"></div>
    <div class="bo-users__more"><a href="{{ $group['link'][1] }}" class="bo-section-link bo-text-blue">{{ $group['link'][0] }} <i class="fi fi-rr-arrow-small-right"></i></a></div>
</div>

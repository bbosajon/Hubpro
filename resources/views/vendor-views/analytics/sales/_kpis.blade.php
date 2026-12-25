<div class="bo-section-label mb-1">{{ translate('Sales KPIs') }}</div>
<div class="bo-section-caption">{{ translate('Vs previous period') }}</div>
<div class="bo-kpis bo-kpis--4">
    @foreach($kpis as $kpi)
        <div class="bo-kpi">
            <div class="bo-kpi__label">{{ $kpi['label'] }}</div>
            <div class="bo-kpi__value" @if($kpi['title']) title="{{ $kpi['title'] }}" @endif>{{ $kpi['value'] }}</div>
            <div class="bo-kpi__compare">
                @if($kpi['growth'])
                    @include('admin-views.analytics.partials._growth-badge', ['growth' => $kpi['growth']])
                @endif
                <span>{{ $kpi['compare'] }}</span>
            </div>
            <div class="bo-kpi__note" @if($kpi['note_title'] ?? null) title="{{ $kpi['note_title'] }}" @endif>{{ $kpi['note'] }}</div>
        </div>
    @endforeach
</div>

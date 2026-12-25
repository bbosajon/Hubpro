<div class="bo-section-label">{{ translate('Business KPIs') }}</div>
<div class="bo-kpis">
    @foreach($kpis as $kpi)
        <div class="bo-kpi bo-kpi--{{ $kpi['key'] }}">
            <div class="bo-kpi__label">{{ $kpi['label'] }}</div>
            <div class="bo-kpi__value {{ $kpi['is_negative'] ? 'bo-negative' : '' }}" title="{{ $kpi['full_value'] }}">{{ $kpi['value'] }}</div>
            <div class="bo-kpi__compare">
                @include('admin-views.analytics.partials._growth-badge', ['growth' => $kpi['growth']])
                <span title="{{ $kpi['full_previous'] }}">{{ translate('Prev. period') }} {{ $kpi['previous'] }}</span>
            </div>
            @if($kpi['note'])
                <div class="bo-bar__meta">{{ $kpi['note'] }}</div>
            @endif
            <a href="{{ $kpi['link_url'] }}" class="bo-kpi__link">{{ $kpi['link_label'] }} <i class="fi fi-rr-arrow-small-right"></i></a>
        </div>
    @endforeach
</div>

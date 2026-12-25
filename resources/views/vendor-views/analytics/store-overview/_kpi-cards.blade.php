<div class="bo-section-label">{{ translate('Store KPIs') }}</div>
<div class="bo-kpis">
    @foreach($kpis as $kpi)
        <div class="bo-kpi bo-kpi--{{ $kpi['key'] }}">
            <div class="bo-kpi__label">{{ $kpi['label'] }}</div>
            <div class="bo-kpi__value {{ $kpi['is_negative'] ? 'bo-negative' : '' }}" title="{{ $kpi['full_value'] }}">{{ $kpi['value'] }}</div>
            <div class="bo-kpi__compare">
                @if($kpi['growth'])
                    @include('admin-views.analytics.partials._growth-badge', ['growth' => $kpi['growth']])
                    <span class="bo-kpi__versus" title="{{ $kpi['full_previous'] }}">{{ translate('vs :amount prev.', ['amount' => $kpi['previous']]) }}</span>
                @else
                    <span>{{ translate('Current balance') }}</span>
                @endif
            </div>
            @isset($kpi['note'])
                <div class="bo-bar__meta mt-1">{{ $kpi['note'] }}</div>
            @endisset
            @if($kpi['link_url'])
                <a href="{{ $kpi['link_url'] }}" class="bo-kpi__link">{{ $kpi['link_label'] }} <i class="fi fi-rr-arrow-small-right"></i></a>
            @endif
        </div>
    @endforeach
</div>

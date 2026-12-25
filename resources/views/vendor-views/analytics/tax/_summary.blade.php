<div class="bo-section-label mb-1">{{ translate('Tax summary') }}</div>
<div class="bo-section-caption">{{ translate('Tax collected on your delivered orders') }}</div>
<div class="bo-kpis bo-kpis--4">
    @foreach($summary as $card)
        <div class="bo-kpi">
            <div class="bo-kpi__label">{{ $card['label'] }}</div>
            <div class="bo-kpi__value bo-text-{{ $card['tone'] }}" title="{{ $card['full_value'] }}">{{ $card['value'] }}</div>
            <div class="bo-kpi__compare">@include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])<span>{{ translate('Vs previous period') }}</span></div>
            <div class="bo-kpi__note">{{ $card['note'] }}</div>
        </div>
    @endforeach
</div>

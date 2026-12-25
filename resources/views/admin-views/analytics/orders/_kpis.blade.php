<div class="bo-section-label mb-1">{{ translate('Order KPIs') }}</div>
<div class="bo-section-caption">{{ translate('Vs previous period') }}</div>
<div class="bo-kpis bo-kpis--5 {{ $kpis['cancelled'] === null ? 'bo-kpis--without-cancelled' : '' }}">
    <div class="bo-kpi">
        <div class="bo-kpi__label">{{ translate('Total orders') }}</div>
        <div class="bo-kpi__value">{{ $kpis['total']['value'] }}</div>
        <div class="bo-kpi__compare">
            @include('admin-views.analytics.partials._growth-badge', ['growth' => $kpis['total']['growth']])
            <span>{{ translate('Vs previous period') }}</span>
        </div>
        <div class="bo-kpi__note">{{ $kpis['total']['note'] }}</div>
    </div>
    <div class="bo-kpi">
        <div class="bo-kpi__label">{{ translate('Order growth') }}</div>
        <div class="bo-kpi__value {{ $kpis['growth']['positive'] ? 'bo-kpi__value--accent' : 'bo-negative' }}">{{ $kpis['growth']['value'] }}</div>
        <div class="bo-kpi__note">{{ $kpis['growth']['note'] }}</div>
    </div>
    <div class="bo-kpi">
        <div class="bo-kpi__label">{{ translate('Avg. order value') }}</div>
        <div class="bo-kpi__value" title="{{ $kpis['average']['title'] }}">{{ $kpis['average']['value'] }}</div>
        <div class="bo-kpi__compare">
            @include('admin-views.analytics.partials._growth-badge', ['growth' => $kpis['average']['growth']])
            <span>{{ translate('Vs previous period') }}</span>
        </div>
    </div>
    <div class="bo-kpi bo-kpi--tint-good">
        <div class="bo-kpi__label bo-text-good">{{ translate('Completed orders') }}</div>
        <div class="bo-kpi__value bo-text-good">{{ number_format($kpis['completed']['count']) }}</div>
        <div class="bo-kpi__compare bo-text-good">{{ translate(':percent% of total', ['percent' => $kpis['completed']['share']]) }}</div>
        <div class="bo-bar__track mt-auto"><div class="bo-bar__fill bo-bar__fill--good" style="width: {{ $kpis['completed']['share'] }}%"></div></div>
    </div>
    @if($kpis['cancelled'] !== null)
        <div class="bo-kpi bo-kpi--tint-bad">
            <div class="bo-kpi__label bo-negative">{{ translate('Cancelled orders') }}</div>
            <div class="bo-kpi__value bo-negative">{{ number_format($kpis['cancelled']['count']) }}</div>
            <div class="bo-kpi__compare bo-negative">{{ translate(':percent% of total', ['percent' => $kpis['cancelled']['share']]) }}</div>
            <div class="bo-bar__track mt-auto"><div class="bo-bar__fill bo-bar__fill--bad" style="width: {{ $kpis['cancelled']['share'] }}%"></div></div>
        </div>
    @endif
</div>
@if($auctionRates)
    @include('admin-views.analytics.sales._rates', ['rates' => $auctionRates])
@else
<div class="bo-rates bo-rates--single">
    @if($pendingOrdersUrl)
        <a href="{{ $pendingOrdersUrl }}" class="bo-rates__item">
            <span>{{ translate('Order pending') }}</span>
            <span class="bo-rates__value">{{ number_format($pendingOrders) }}</span>
        </a>
    @else
        <div class="bo-rates__item">
            <span>{{ translate('Order pending') }}</span>
            <span class="bo-rates__value">{{ number_format($pendingOrders) }}</span>
        </div>
    @endif
</div>
@endif

<div class="bo-section-label mb-1">{{ translate('Order KPIs') }}</div>
<div class="bo-section-caption">{{ translate('Vs previous period') }}</div>
<div class="bo-kpis bo-kpis--{{ count($kpis) }}">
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
        <div class="bo-kpi__label">{{ $isAuctionReport ? translate('Ready to delivery') : translate('In progress') }}</div>
        <div class="bo-kpi__value">{{ number_format($kpis['in_progress']['count']) }}</div>
        <div class="bo-kpi__compare"><span>{{ $kpis['in_progress']['note'] }}</span></div>
        <div class="bo-kpi__note">{{ translate(':percent% of total', ['percent' => number_format($kpis['in_progress']['share'], 1)]) }}</div>
    </div>
    <div class="bo-kpi">
        <div class="bo-kpi__label">{{ $isAuctionReport ? translate('Unsold auctions') : translate('Returned orders') }}</div>
        <div class="bo-kpi__value">{{ number_format($kpis['returned']['count']) }}</div>
        <div class="bo-kpi__compare">
            @include('admin-views.analytics.partials._growth-badge', ['growth' => $kpis['returned']['growth']])
            <span>{{ translate('Vs previous period') }}</span>
        </div>
        <div class="bo-kpi__note">{{ translate(':percent% of total', ['percent' => number_format($kpis['returned']['share'], 1)]) }}</div>
    </div>
    <div class="bo-kpi bo-kpi--tint-good">
        <div class="bo-kpi__label bo-text-good">{{ translate('Delivered orders') }}</div>
        <div class="bo-kpi__value bo-text-good">{{ number_format($kpis['delivered']['count']) }}</div>
        <div class="bo-kpi__compare bo-text-good">{{ translate(':percent% of total', ['percent' => number_format($kpis['delivered']['share'], 1)]) }}</div>
        <div class="bo-bar__track mt-auto"><div class="bo-bar__fill bo-bar__fill--good" style="width: {{ $kpis['delivered']['share'] }}%"></div></div>
    </div>
    @isset($kpis['canceled'])
    <div class="bo-kpi bo-kpi--tint-bad">
        <div class="bo-kpi__label bo-negative">{{ translate('Canceled orders') }}</div>
        <div class="bo-kpi__value bo-negative">{{ number_format($kpis['canceled']['count']) }}</div>
        <div class="bo-kpi__compare bo-negative">{{ translate(':percent% of total', ['percent' => number_format($kpis['canceled']['share'], 1)]) }}</div>
        <div class="bo-bar__track mt-auto"><div class="bo-bar__fill bo-bar__fill--bad" style="width: {{ $kpis['canceled']['share'] }}%"></div></div>
    </div>
    @endisset
</div>
@if($auctionRates)
    @include('admin-views.analytics.sales._rates', ['rates' => $auctionRates])
@else
<div class="bo-rates bo-rates--single">
    @if($pendingOrdersUrl)
        <a href="{{ $pendingOrdersUrl }}" class="bo-rates__item">
            <span>{{ translate('Pending orders') }}</span>
            <span class="bo-rates__value">{{ number_format($pendingOrders) }}</span>
        </a>
    @else
        <div class="bo-rates__item">
            <span>{{ translate('Pending orders') }}</span>
            <span class="bo-rates__value">{{ number_format($pendingOrders) }}</span>
        </div>
    @endif
</div>
@endif

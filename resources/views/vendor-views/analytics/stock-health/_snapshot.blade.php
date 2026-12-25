<div class="bo-section-label mb-1">{{ translate('Stock snapshot') }}</div>
<div class="bo-section-caption">{{ translate('Your inventory right now') }} · {{ translate('Current snapshot, no date range') }}</div>
<div class="bo-kpis bo-kpis--4 bo-stock-kpis {{ $hasRestockRequests ? '' : 'bo-stock-kpis--3' }} mb-4">
    <div class="bo-kpi">
        <div class="bo-kpi__label">{{ translate('Stock units') }}</div>
        <div class="bo-kpi__value">{{ $snapshot['units'] }}</div>
        <div class="bo-bar__meta">{{ $snapshot['products'] }}</div>
        <div class="bo-stock-kpi__foot"><span class="bo-dot bo-dot--completed"></span>{{ $snapshot['healthy'] }}</div>
    </div>
    <div class="bo-kpi bo-tint-amber">
        <div class="bo-stock-kpi__head"><span class="bo-kpi__label bo-text-amber">{{ translate('Low stock') }}</span><i class="fi fi-rr-triangle-warning bo-text-amber" aria-hidden="true"></i></div>
        <div class="bo-kpi__value bo-text-amber">{{ $snapshot['low'] }}</div>
        <div class="bo-bar__meta bo-text-amber">{{ $snapshot['low_note'] }}</div>
        <div class="bo-bar__track mt-2"><div class="bo-bar__fill bo-bar__fill--amber" style="width: {{ $snapshot['low_share'] }}%"></div></div>
        <div class="bo-bar__meta">{{ translate(':percent% of physical products', ['percent' => $snapshot['low_share']]) }}</div>
    </div>
    <div class="bo-kpi bo-tint-bad">
        <div class="bo-stock-kpi__head"><span class="bo-kpi__label bo-text-bad">{{ translate('Out of stock') }}</span><i class="fi fi-rr-cross-circle bo-text-bad" aria-hidden="true"></i></div>
        <div class="bo-kpi__value bo-text-bad">{{ $snapshot['out'] }}</div>
        <div class="bo-bar__meta bo-text-bad">{{ translate('Products with no stock') }}</div>
        <div class="bo-bar__track mt-2"><div class="bo-bar__fill bo-bar__fill--bad" style="width: {{ $snapshot['out_share'] }}%"></div></div>
        <div class="bo-bar__meta">{{ translate(':percent% of physical products', ['percent' => $snapshot['out_share']]) }}</div>
    </div>
    @if($hasRestockRequests)
        <div class="bo-kpi">
            <div class="bo-kpi__label">{{ translate('Waiting for restock') }}</div>
            <div class="bo-kpi__value">{{ $snapshot['restock_requests'] }}</div>
            <div class="bo-bar__meta">{{ translate('Customer restock requests') }}</div>
            <div class="bo-stock-kpi__foot"><span class="bo-dot bo-dot--completed"></span>{{ $snapshot['restock_products'] }}</div>
        </div>
    @endif
</div>

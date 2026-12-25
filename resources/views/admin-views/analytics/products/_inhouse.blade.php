<div class="bo-section-label mb-1">{{ translate('In-house store performance') }}</div>
<div class="bo-section-caption">{{ translate('Performance of marketplace-owned products') }}</div>
<div class="bo-kpis {{ count($inhouse['cards']) === 3 ? 'bo-kpis--3' : 'bo-kpis--2' }} {{ $isAuctionReport ? 'bo-kpis--fill-1' : '' }} mb-3">
    @foreach($inhouse['cards'] as $card)
        <div class="bo-kpi" @isset($card['title']) title="{{ $card['title'] }}" @endisset>
            <div class="bo-kpi__label bo-text-violet">{{ $card['label'] }}</div>
            <div class="bo-kpi__value bo-kpi__value--md bo-text-violet" @isset($card['full_value']) title="{{ $card['full_value'] }}" @endisset>{{ $card['value'] }}</div>
            <div class="bo-kpi__compare">
                @include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])
                <span>{{ translate('Vs previous period') }}</span>
            </div>
            @if(!empty($card['note']))
                <div class="bo-kpi__note">{{ $card['note'] }}</div>
            @endif
        </div>
    @endforeach
</div>
<div class="bo-panel mb-4">
    <div class="bo-panel__head">
        <h3 class="bo-panel__title">{{ translate('Top in-house products') }}</h3>
        <span class="bo-bar__meta"><span class="bo-dot bo-dot--violet"></span>{{ translate('In-house store') }}</span>
    </div>
    @if(count($inhouse['top']))
        <div class="bo-product-bar bo-product-bar--metrics bo-product-bar--share bo-product-bar__legend"><span>{{ translate('Sales') }}</span><span>{{ translate('Orders') }}</span></div>
        @foreach($inhouse['top'] as $index => $row)
            <div class="bo-product-bar bo-product-bar--metrics bo-product-bar--share">
                <span class="bo-table__rank {{ $index === 0 ? 'bo-table__rank--top' : '' }}">{{ $index + 1 }}</span>
                <div class="bo-product-bar__name">
                    <div class="bo-ranking__name">{{ $row['name'] }}</div>
                    <div class="bo-ranking__sub">{{ $row['category'] }}</div>
                </div>
                <div class="bo-bar__track bo-product-bar__track"><div class="bo-bar__fill bo-bar__fill--wholesale" style="width: {{ $row['share'] }}%"></div></div>
                <span class="bo-bar__meta">{{ $row['share'] }}%</span>
                <span class="bo-bar__amount" title="{{ $row['full_sales'] }}">{{ $row['sales'] }}</span>
                <span class="bo-bar__meta" title="{{ translate('Orders') }}">{{ $row['orders'] }}</span>
            </div>
        @endforeach
    @else
        <div class="bo-empty">{{ translate('No in-house sales in this period') }}</div>
    @endif
</div>

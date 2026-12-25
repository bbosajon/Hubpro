<div class="bo-section-label mb-1">{{ translate('Product portfolio') }}</div>
<div class="bo-section-caption">{{ translate('Catalogue counts are current') }}</div>
<div class="bo-portfolio bo-portfolio--products">
    <div class="bo-kpi bo-card">
        <div class="bo-kpi__label">{{ translate('Total products') }}</div>
        <div class="bo-kpi__value">{{ $portfolio['total'] }}</div>
        <div class="bo-kpi__compare">
            @include('admin-views.analytics.partials._growth-badge', ['growth' => $portfolio['growth']])
            <span>{{ translate('Vs previous period') }}</span>
        </div>
        <div class="bo-portfolio__split {{ isset($portfolio['customer']) ? 'bo-portfolio__split--3' : '' }}">
            <div><span class="bo-bar__meta">{{ translate('In-house') }}</span><strong class="bo-text-violet">{{ $portfolio['inhouse']['value'] }}</strong></div>
            <div><span class="bo-bar__meta">{{ translate('Vendor') }}</span><strong class="bo-text-blue">{{ $portfolio['vendor']['value'] }}</strong></div>
            @if(isset($portfolio['customer']))
                <div><span class="bo-bar__meta">{{ translate('Customer') }}</span><strong>{{ $portfolio['customer']['value'] }}</strong></div>
            @endif
        </div>
    </div>
    <div class="bo-kpi bo-card bo-tint-violet">
        <div class="bo-kpi__label bo-text-violet">{{ translate('In-house products') }}</div>
        <div class="bo-kpi__value bo-text-violet">{{ $portfolio['inhouse']['value'] }}</div>
        <div class="bo-bar__meta">{{ translate(':percent% of total', ['percent' => $portfolio['inhouse']['share']]) }}</div>
        <div class="bo-bar__track mt-auto"><div class="bo-bar__fill bo-bar__fill--wholesale" style="width: {{ $portfolio['inhouse']['share'] }}%"></div></div>
    </div>
    <div class="bo-kpi bo-card bo-tint-blue">
        <div class="bo-kpi__label bo-text-blue">{{ translate('Vendor products') }}</div>
        <div class="bo-kpi__value bo-text-blue">{{ $portfolio['vendor']['value'] }}</div>
        <div class="bo-bar__meta">{{ translate(':percent% of total', ['percent' => $portfolio['vendor']['share']]) }}</div>
        <div class="bo-portfolio__pending">
            <span class="bo-bar__meta">{{ translate('Product pending request') }}</span>
            <strong class="bo-text-blue">{{ $portfolio['vendor']['pending'] }}</strong>
        </div>
        <div class="bo-bar__track mt-auto"><div class="bo-bar__fill bo-bar__fill--retail" style="width: {{ $portfolio['vendor']['share'] }}%"></div></div>
    </div>
    <div class="bo-kpi bo-card bo-tint-good">
        <div class="bo-kpi__label bo-text-good">{{ translate('Active') }}</div>
        <div class="bo-kpi__value bo-text-good">{{ $portfolio['active']['value'] }}</div>
        <div class="bo-bar__meta">{{ translate(':percent% of total', ['percent' => $portfolio['active']['share']]) }}</div>
        <div class="bo-bar__track mt-auto"><div class="bo-bar__fill bo-bar__fill--good" style="width: {{ $portfolio['active']['share'] }}%"></div></div>
    </div>
    <div class="bo-portfolio__stack">
        <div class="bo-kpi bo-card">
            <div class="bo-kpi__label">{{ translate('Inactive') }}</div>
            <div class="bo-kpi__value bo-kpi__value--sm">{{ $portfolio['inactive']['value'] }}</div>
            <div class="bo-bar__meta">{{ translate(':percent% of total', ['percent' => $portfolio['inactive']['share']]) }}</div>
        </div>
        @if($isAuctionReport)
            <div class="bo-kpi bo-card bo-tint-good">
                <div class="bo-kpi__label bo-text-good">{{ translate('Sold auctions') }}</div>
                <div class="bo-kpi__value bo-kpi__value--sm bo-text-good">{{ $portfolio['sold']['value'] }}</div>
                <div class="bo-bar__meta">{{ translate(':percent% of total', ['percent' => $portfolio['sold']['share']]) }}</div>
            </div>
        @elseif($portfolio['out_of_stock']['is_shown'])
            <div class="bo-kpi bo-card bo-tint-amber">
                <div class="bo-kpi__label bo-text-amber">{{ translate('Out of stock') }}</div>
                <div class="bo-kpi__value bo-kpi__value--sm bo-text-amber">{{ $portfolio['out_of_stock']['value'] }}</div>
                <div class="bo-bar__meta">{{ translate(':percent% of active', ['percent' => $portfolio['out_of_stock']['share']]) }}</div>
            </div>
        @endif
    </div>
</div>
<div class="bo-kpis bo-kpis--2 mb-4">
    @foreach($totals as $card)
        <div class="bo-kpi" @isset($card['title']) title="{{ $card['title'] }}" @endisset>
            <div class="bo-kpi__label">{{ $card['label'] }}</div>
            <div class="bo-kpi__value bo-kpi__value--md" @isset($card['full_value']) title="{{ $card['full_value'] }}" @endisset>{{ $card['value'] }}</div>
            <div class="bo-kpi__compare">
                @include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])
                <span>{{ translate('Vs previous period') }}</span>
            </div>
        </div>
    @endforeach
</div>

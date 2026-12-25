<div class="bo-section-label mb-1">{{ translate('Catalog summary') }}</div>
<div class="bo-section-caption">{{ translate('Your store catalogue') }} · {{ translate('Catalogue counts are current') }}</div>
<div class="bo-portfolio bo-portfolio--products">
    <div class="bo-kpi bo-card">
        <div class="bo-kpi__label">{{ translate('Total products') }}</div>
        <div class="bo-kpi__value">{{ $portfolio['total'] }}</div>
        <div class="bo-kpi__compare">
            @include('admin-views.analytics.partials._growth-badge', ['growth' => $portfolio['growth']])
            <span>{{ translate('Vs previous period') }}</span>
        </div>
        @if($portfolio['has_type_split'])
            <div class="bo-portfolio__split">
                <div><span class="bo-bar__meta">{{ translate('Physical') }}</span><strong class="bo-text-violet">{{ $portfolio['physical'] }}</strong></div>
                <div><span class="bo-bar__meta">{{ translate('Digital') }}</span><strong class="bo-text-blue">{{ $portfolio['digital'] }}</strong></div>
            </div>
        @endif
    </div>
    @if($isAuctionReport)
        <div class="bo-kpi bo-card bo-tint-violet">
            <div class="bo-kpi__label bo-text-violet">{{ translate('Sold auctions') }}</div>
            <div class="bo-kpi__value bo-text-violet">{{ $portfolio['sold']['value'] }}</div>
            <div class="bo-bar__meta bo-text-violet">{{ translate(':percent% of total', ['percent' => $portfolio['sold']['share']]) }}</div>
            <div class="bo-bar__track mt-auto"><div class="bo-bar__fill bo-bar__fill--violet" style="width: {{ $portfolio['sold']['share'] }}%"></div></div>
        </div>
    @else
        <div class="bo-kpi bo-card bo-tint-violet">
            <div class="bo-kpi__label bo-text-violet">{{ translate('Average rating') }}</div>
            <div class="bo-kpi__value bo-text-violet">{{ $portfolio['rating']['value'] }} <i class="fi fi-sr-star"></i></div>
            <div class="bo-bar__meta bo-text-violet">{{ $portfolio['rating']['reviews'] }}</div>
            <div class="bo-bar__track mt-auto"><div class="bo-bar__fill bo-bar__fill--violet" style="width: {{ $portfolio['rating']['bar'] }}%"></div></div>
        </div>
    @endif
    <div class="bo-kpi bo-card bo-tint-blue">
        <div class="bo-kpi__label bo-text-blue">{{ translate('In review') }}</div>
        <div class="bo-kpi__value bo-text-bad">{{ $portfolio['pending']['value'] }}</div>
        <div class="bo-bar__meta bo-text-blue">{{ translate(':percent% of total', ['percent' => $portfolio['pending']['share']]) }}</div>
        <div class="bo-portfolio__pending">
            <span class="bo-bar__meta">{{ translate('Submitted this period') }}</span>
            <strong class="bo-text-blue">{{ $portfolio['pending']['submitted'] }}</strong>
        </div>
        <div class="bo-bar__track mt-auto"><div class="bo-bar__fill bo-bar__fill--retail" style="width: {{ $portfolio['pending']['share'] }}%"></div></div>
    </div>
    <div class="bo-kpi bo-card bo-tint-good">
        <div class="bo-kpi__label bo-text-good">{{ translate('Active') }}</div>
        <div class="bo-kpi__value bo-text-good">{{ $portfolio['active']['value'] }}</div>
        <div class="bo-bar__meta bo-text-good">{{ translate(':percent% of total', ['percent' => $portfolio['active']['share']]) }}</div>
        <div class="bo-bar__track mt-auto"><div class="bo-bar__fill bo-bar__fill--good" style="width: {{ $portfolio['active']['share'] }}%"></div></div>
    </div>
    <div class="bo-portfolio__stack">
        @if($portfolio['inactive']['is_shown'])
            <div class="bo-kpi bo-card">
                <div class="bo-kpi__label">{{ translate('Inactive') }}</div>
                <div class="bo-kpi__value bo-kpi__value--sm">{{ $portfolio['inactive']['value'] }}</div>
                <div class="bo-bar__meta">{{ translate(':percent% of total', ['percent' => $portfolio['inactive']['share']]) }}</div>
            </div>
        @endif
        <div class="bo-kpi bo-card">
            <div class="bo-kpi__label bo-text-bad">{{ translate('Denied') }}</div>
            <div class="bo-kpi__value bo-kpi__value--sm">{{ $portfolio['denied']['value'] }}</div>
            <div class="bo-bar__meta">{{ translate(':percent% of total', ['percent' => $portfolio['denied']['share']]) }}</div>
        </div>
        @if(! $isAuctionReport && $portfolio['out_of_stock']['is_shown'])
            <div class="bo-kpi bo-card bo-tint-amber">
                <div class="bo-kpi__label bo-text-amber">{{ translate('Out of stock') }}</div>
                <div class="bo-kpi__value bo-kpi__value--sm bo-text-amber">{{ $portfolio['out_of_stock']['value'] }}</div>
                <div class="bo-bar__meta bo-text-amber">{{ translate(':percent% of active', ['percent' => $portfolio['out_of_stock']['share']]) }}</div>
            </div>
        @endif
    </div>
</div>
<div class="bo-kpis bo-kpis--3 mb-4">
    @foreach($totals as $card)
        <div class="bo-kpi">
            <div class="bo-kpi__label">{{ $card['label'] }}</div>
            <div class="bo-kpi__value bo-kpi__value--md" title="{{ $card['full_value'] ?? '' }}">{{ $card['value'] }}</div>
            <div class="bo-kpi__compare">
                @include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])
                <span>{{ translate('Vs previous period') }}</span>
            </div>
        </div>
    @endforeach
</div>

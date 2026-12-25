<div class="bo-section-label mb-1">{{ translate('Ratings and reviews') }}</div>
<div class="bo-section-caption">{{ translate('How customers rate your products') }}</div>
<div class="bo-kpis bo-kpis--3 mb-3">
    @foreach($ratings['cards'] as $card)
        <div class="bo-kpi bo-tint-violet">
            <div class="bo-kpi__label bo-text-violet">{{ $card['label'] }}</div>
            <div class="bo-kpi__value bo-kpi__value--md bo-text-violet">{{ $card['value'] }} @if($card['star'])<i class="fi fi-sr-star"></i>@endif</div>
            <div class="bo-kpi__compare">
                @include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])
                <span>{{ translate('Vs previous period') }}</span>
            </div>
        </div>
    @endforeach
</div>
<div class="bo-panel mb-4">
    <div class="bo-panel__head">
        <h3 class="bo-panel__title">{{ translate('Rating distribution') }}</h3>
    </div>
    @foreach($ratings['distribution'] as $index => $row)
        <div class="bo-product-bar bo-product-bar--rating">
            <span class="bo-table__rank {{ $index === 0 ? 'bo-table__rank--top' : '' }}">{{ $index + 1 }}</span>
            <div class="bo-product-bar__name">
                <div class="bo-ranking__name">{{ $row['label'] }}</div>
                <div class="bo-ranking__sub">{{ $row['caption'] }}</div>
            </div>
            <div class="bo-bar__track bo-product-bar__track"><div class="bo-bar__fill bo-bar__fill--violet" style="width: {{ $row['bar'] }}%"></div></div>
            <div class="bo-rating-stats">
                <span class="bo-rating-stats__count">{{ $row['count'] }}</span>
                <span class="bo-rating-stats__share">{{ $row['share'] }}%</span>
                <span class="bo-rating-stats__change">@include('admin-views.analytics.partials._growth-badge', ['growth' => $row['change']])</span>
            </div>
        </div>
    @endforeach
    <div class="bo-rating-stats bo-rating-stats--legend">
        <span>{{ translate('Reviews') }}</span>
        <span>{{ translate('Share') }}</span>
        <span>{{ translate('Vs prev.') }}</span>
    </div>
</div>

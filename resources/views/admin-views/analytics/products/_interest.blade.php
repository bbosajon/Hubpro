<div class="bo-section-label mb-1">{{ translate('Product interest') }}</div>
@php($isCombinedInterest = $isCombinedInterest ?? false)
<div class="bo-section-caption">{{ $isCombinedInterest ? translate('Customer wishlist and saved auction activity') : ($isAuctionReport ? translate('Saved auction activity and most-saved auctions') : translate('Customer wishlist activity and most-wishlisted products')) }}</div>
<div class="row bo-row-gap">
    <div class="col-lg-6">
        <div class="bo-panel">
            <div class="bo-panel__head mb-1">
                <h3 class="bo-panel__title">{{ $isCombinedInterest ? translate('Wishlist/Saved trend') : ($isAuctionReport ? translate('Saved auction trend') : translate('Wishlist trend')) }}</h3>
                @if($wishlist['follows_dates'] ?? false)
                    @if($filters['has_interval_choice'])
                        <div class="bo-segmented" role="group" aria-label="{{ translate('Interval') }}">
                            @foreach($filters['intervals'] as $value => $label)
                                <button type="button" class="{{ $filters['interval'] === $value ? 'active' : '' }}" data-report-interval-button="{{ $value }}">{{ $label }}</button>
                            @endforeach
                        </div>
                    @endif
                @else
                    <span class="bo-bar__meta">{{ $wishlist['range'] }}</span>
                @endif
            </div>
            <div class="d-flex align-items-center gap-2 mb-2">
                <span class="bo-kpi__value bo-kpi__value--md">{{ $wishlist['total'] }}</span>
                @include('admin-views.analytics.partials._growth-badge', ['growth' => $wishlist['growth']])
                <span class="bo-bar__meta">{{ translate('In this period') }}</span>
            </div>
            <div id="wishlist-trend-chart" data-report-chart="{{ json_encode($wishlist['chart']) }}"></div>
            @if($wishlist['follows_dates'] ?? false)
                <div class="bo-bar__meta">{{ $isAuctionReport ? translate('Removed saves are not kept, so a save that was removed later is not counted.') : translate('Removed wishlist items are not kept, so an item that was removed later is not counted.') }}</div>
            @else
                <div class="bo-bar__meta">{{ $isAuctionReport ? translate('Removed saves are not kept, so earlier months only count auctions still saved.') : translate('Removed wishlist items are not kept, so earlier months only count wishlists still saved.') }}</div>
            @endif
        </div>
    </div>
    <div class="col-lg-6">
        <div class="bo-panel">
            <div class="bo-panel__head">
                <h3 class="bo-panel__title">{{ $isCombinedInterest ? translate('Most wishlisted/saved') : ($isAuctionReport ? translate('Most saved auctions') : translate('Most wishlisted products')) }}</h3>
                <span class="bo-bar__meta"><span class="bo-dot bo-dot--violet"></span>{{ $isCombinedInterest ? translate('Total wishlist/saved count') : ($isAuctionReport ? translate('Total saved count') : translate('Total wishlist count')) }}</span>
            </div>
            @forelse($wishlist['top'] as $index => $row)
                <div class="bo-product-bar bo-product-bar--share">
                    <span class="bo-table__rank {{ $index === 0 ? 'bo-table__rank--top' : '' }}">{{ $index + 1 }}</span>
                    <div class="bo-product-bar__name">
                        <div class="bo-ranking__name">{{ $row['name'] }}</div>
                        <div class="bo-ranking__sub">{{ $row['category'] }}</div>
                    </div>
                    <div class="bo-bar__track bo-product-bar__track"><div class="bo-bar__fill bo-bar__fill--wholesale" style="width: {{ $row['share'] }}%"></div></div>
                    <span class="bo-bar__meta">{{ $row['share'] }}%</span>
                    <span class="bo-bar__amount">{{ $row['value'] }}</span>
                </div>
            @empty
                <div class="bo-empty">{{ $isCombinedInterest ? translate('No wishlisted or saved items yet') : ($isAuctionReport ? translate('No saved auctions yet') : translate('No wishlisted products yet')) }}</div>
            @endforelse
        </div>
    </div>
</div>

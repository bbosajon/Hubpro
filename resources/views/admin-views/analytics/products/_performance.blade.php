<div class="bo-panel__head mb-2">
    <div>
        <div class="bo-section-label mb-1">{{ translate('Product performance') }}</div>
        <div class="bo-section-caption mb-0 mt-0">{{ translate('Top-performing products across sales and orders') }}</div>
    </div>
    <div class="bo-segmented" role="tablist">
        @foreach($performance['tabs'] as $key => $label)
            <button type="button" role="tab" class="{{ $key === 'sales' ? 'active' : '' }}" data-panel-tab="{{ $key }}" data-panel-group="product-performance" data-panel-title="{{ translate('Top products by :metric', ['metric' => $label]) }}" aria-selected="{{ $key === 'sales' ? 'true' : 'false' }}">{{ $label }}</button>
        @endforeach
    </div>
</div>
<div class="bo-panel mb-4">
    <div class="bo-panel__head">
        <h3 class="bo-panel__title" data-panel-label data-panel-group="product-performance">{{ translate('Top products by :metric', ['metric' => $performance['tabs']['sales']]) }}</h3>
        @if($productListUrl)
            <a href="{{ $productListUrl }}" class="bo-section-link">{{ translate('View all products') }} <i class="fi fi-rr-arrow-small-right"></i></a>
        @endif
    </div>
    @foreach($performance['lists'] as $key => $rows)
        <div class="bo-product-bars {{ $key === 'sales' ? '' : 'd-none' }}" data-panel="{{ $key }}" data-panel-group="product-performance">
            @forelse($rows as $index => $row)
                <div class="bo-product-bar bo-product-bar--owner bo-product-bar--share">
                    <span class="bo-table__rank {{ $index < 3 ? 'bo-table__rank--top' : '' }}">{{ $index + 1 }}</span>
                    <div class="bo-product-bar__name">
                        <div class="bo-ranking__name">{{ $row['name'] }}</div>
                        <div class="bo-ranking__sub">{{ $row['category'] }}</div>
                    </div>
                    <div class="bo-bar__track bo-product-bar__track"><div class="bo-bar__fill bo-bar__fill--indigo" style="width: {{ $row['share'] }}%"></div></div>
                    <span class="bo-bar__meta">{{ $row['share'] }}%</span>
                    <span class="bo-bar__amount" title="{{ $row['full_value'] }}">{{ $row['value'] }}</span>
                    <span class="bo-owner-badge {{ $row['inhouse'] ? 'bo-owner-badge--inhouse' : '' }}">{{ $row['owner_label'] }}</span>
                </div>
            @empty
                <div class="bo-empty">{{ translate('No sales in this period') }}</div>
            @endforelse
        </div>
    @endforeach
</div>

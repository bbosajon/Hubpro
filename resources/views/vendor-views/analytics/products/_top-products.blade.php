<div class="bo-panel__head mb-3">
    <div>
        <div class="bo-section-label mb-1">{{ translate('Top products') }}</div>
        <div class="bo-section-caption mb-0 mt-0">{{ translate('Your best products by sales or units sold') }}</div>
    </div>
    <div class="bo-segmented" role="tablist">
        @foreach($topProducts['tabs'] as $key => $label)
            <button type="button" role="tab" class="{{ $loop->first ? 'active' : '' }}" data-panel-tab="{{ $key }}" data-panel-group="vendor-top-products" data-panel-title="{{ $topProducts['titles'][$key] }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}">{{ $label }}</button>
        @endforeach
    </div>
</div>
<div class="bo-panel mb-4">
    <div class="bo-panel__head">
        <h3 class="bo-panel__title" data-panel-label data-panel-group="vendor-top-products">{{ reset($topProducts['titles']) }}</h3>
        <a href="{{ $productListUrl }}" class="bo-section-link">{{ translate('View all products') }} <i class="fi fi-rr-arrow-small-right"></i></a>
    </div>
    @foreach($topProducts['lists'] as $key => $rows)
        <div class="bo-product-bars {{ $loop->first ? '' : 'd-none' }}" data-panel="{{ $key }}" data-panel-group="vendor-top-products">
            @forelse($rows as $index => $row)
                <div class="bo-product-bar">
                    <span class="bo-table__rank {{ $index < 3 ? 'bo-table__rank--top' : '' }}">{{ $index + 1 }}</span>
                    <div class="bo-product-bar__name">
                        <div class="bo-ranking__name">{{ $row['name'] }}</div>
                        <div class="bo-ranking__sub">{{ $row['category'] }}</div>
                    </div>
                    <div class="bo-bar__track bo-product-bar__track"><div class="bo-bar__fill bo-bar__fill--indigo" style="width: {{ $row['bar'] }}%"></div></div>
                    <span class="bo-bar__amount" title="{{ $row['full_value'] }}">{{ $row['value'] }}</span>
                </div>
            @empty
                <div class="bo-empty">{{ translate('No sales in this period') }}</div>
            @endforelse
        </div>
    @endforeach
</div>

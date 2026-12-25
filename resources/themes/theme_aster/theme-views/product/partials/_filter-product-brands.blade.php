@if($web_config['brand_setting'])
    <div class="product-type-physical-section">
        <h6 class="mb-3">{{translate('Brands')}}</h6>
        <div class="products_aside_brands">
            <ul class="common-nav nav flex-column pe-2" data-filter-option-list
                data-more-url="{{ $optionMoreUrl }}" data-next-offset="{{ $optionNextOffset }}" data-has-more="{{ $optionHasMore ? 1 : 0 }}">
                @include('theme-views.product.partials._filter-brand-items')
                <li class="filter-option-sentinel"></li>
            </ul>
        </div>

        @if($optionTotal > 10)
            <div class="d-flex justify-content-center">
                <button
                    class="btn-link text-primary btn_products_aside_brands text-capitalize">{{translate('More brands').'...'}}
                </button>
            </div>
        @endif
    </div>
@endif

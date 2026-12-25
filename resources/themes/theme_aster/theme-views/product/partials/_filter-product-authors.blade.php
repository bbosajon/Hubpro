@if($web_config['digital_product_setting'] && $optionTotal > 0)
    <div class="product-type-digital-section">
        <h6 class="mb-3">
            {{ translate('Authors') }}/{{ translate('Creator') }}/{{ translate('Artist') }}
        </h6>
        <div class="products_aside_brands">
            <ul class="common-nav nav flex-column pe-2" data-filter-option-list
                data-more-url="{{ $optionMoreUrl }}" data-next-offset="{{ $optionNextOffset }}" data-has-more="{{ $optionHasMore ? 1 : 0 }}">
                @include('theme-views.product.partials._filter-author-items')
                <li class="filter-option-sentinel"></li>
            </ul>
        </div>

        @if($optionTotal > 10)
            <div class="d-flex justify-content-center">
                <button
                    class="btn-link text-primary btn_products_aside_brands text-capitalize">{{translate('More authors').'...'}}
                </button>
            </div>
        @endif
    </div>
@endif

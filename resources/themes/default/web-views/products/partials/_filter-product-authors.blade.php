@if($web_config['digital_product_setting'] && $optionTotal > 0)
    <div class="product-type-digital-section search-product-attribute-container">
        <h6 class="font-semibold fs-13 mb-2">
            {{ translate('Authors') }}/{{ translate('Creator') }}/{{ translate('Artist') }}
        </h6>
        <div class="pb-2">
            <div class="input-group-overlay input-group-sm">
                <input placeholder="{{ translate('Search by name') }}"
                       class="__inline-38 cz-filter-search form-control form-control-sm appended-form-control search-product-attribute"
                       type="text">
                <div class="input-group-append-overlay">
                    <span class="input-group-text">
                        <i class="czi-search"></i>
                    </span>
                </div>
            </div>
        </div>
        <ul class="__brands-cate-wrap attribute-list" data-simplebar
            data-simplebar-auto-hide="false" data-filter-option-list
            data-more-url="{{ $optionMoreUrl }}" data-next-offset="{{ $optionNextOffset }}" data-has-more="{{ $optionHasMore ? 1 : 0 }}">
            <div class="no-data-found text-muted" style="display:none;">{{ translate('No Data Found') }}</div>
            @include('web-views.products.partials._filter-option-items')
            <div class="filter-option-sentinel"></div>
        </ul>
    </div>
@endif

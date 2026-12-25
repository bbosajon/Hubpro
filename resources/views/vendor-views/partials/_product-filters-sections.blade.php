@if(isset($filterSection) && in_array('sorting', $filterSection))
    <div class="p-12 p-sm-20 bg-section rounded mb-3 mb-sm-4 text-dark overflow-wrap-anywhere">
        <label for="" class="form-label">{{ translate('Sorting') }}</label>
        <div class="bg-white rounded p-3">
            <div class="row g-3">
                <div class="col-sm-6">
                    <div class="d-flex gap-2">
                        <input class="" type="radio" name="filter_sort_by" id="productSortBy1" value="latest"
                            {{ empty(request('filter_sort_by')) || request('filter_sort_by') == 'latest' ? 'checked' : '' }}>
                        <label class="form-check-label fs-12" for="productSortBy1">
                            {{ translate('Default') }} ({{ translate('Recent Created') }})
                        </label>
                    </div>
                </div>
                <div class="col-sm-6">
                    <div class="d-flex gap-2">
                        <input class="" type="radio" name="filter_sort_by" id="productSortBy2" value="oldest"
                            {{ request('filter_sort_by') == 'oldest' ? 'checked' : '' }}>
                        <label class="form-check-label fs-12" for="productSortBy2">
                            {{ translate('Show Older First') }}
                        </label>
                    </div>
                </div>
                <div class="col-sm-6">
                    <div class="d-flex gap-2">
                        <input class="" type="radio" name="filter_sort_by" id="productSortBy3" value="best-selling"
                            {{ request('filter_sort_by') == 'best-selling' ? 'checked' : '' }}>
                        <label class="form-check-label fs-12" for="productSortBy3">
                            {{ translate('Top Selling Products') }}
                        </label>
                    </div>
                </div>
                <div class="col-sm-6">
                    <div class="d-flex gap-2">
                        <input class="" type="radio" name="filter_sort_by" id="productSortBy4" value="most-favorite"
                            {{ request('filter_sort_by') == 'most-favorite' ? 'checked' : '' }}>
                        <label class="form-check-label fs-12" for="productSortBy4">
                            {{ translate('Most Popular Products') }}
                        </label>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endif

@if(isset($filterSection) && in_array('product_type', $filterSection))
    <div class="p-12 p-sm-20 bg-section rounded mb-3 mb-sm-20 overflow-wrap-anywhere">
        <label for="" class="form-label title-color">{{ translate('Product Type') }}</label>
        <div class="bg-white rounded checkbox-16 p-3 pb-30 max-h-300 overflow-x-hidden overflow-y-auto">
            <div class="row g-3">
                <div class="col-sm-6">
                    <div class="d-flex gap-2">
                        <input class="cursor-pointer" type="checkbox" name="filter_product_types[]"
                               id="productType1" value="physical"
                            {{ in_array('physical', request('filter_product_types', [])) ? 'checked' : '' }}>
                        <label class="form-check-label fs-12 cursor-pointer" for="productType1">
                            {{ translate('Physical') }}
                        </label>
                    </div>
                </div>
                <div class="col-sm-6">
                    <div class="d-flex gap-2">
                        <input class="cursor-pointer" type="checkbox" name="filter_product_types[]"
                               id="productType2" value="digital"
                            {{ in_array('digital', request('filter_product_types', [])) ? 'checked' : '' }}>
                        <label class="form-check-label fs-12 cursor-pointer" for="productType2">
                            {{ translate('Digital') }}
                        </label>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endif

@if(isset($filterSection) && in_array('product_status', $filterSection))
    <div class="p-12 p-sm-20 bg-section rounded mb-3 mb-sm-20 overflow-wrap-anywhere">
        <label for="" class="form-label title-color">{{ translate('Status') }}</label>
        <div class="bg-white rounded p-3 pb-30 max-h-300 overflow-x-hidden overflow-y-auto">
            <div class="row g-3">
                <div class="col-sm-6">
                    <div class="d-flex gap-2">
                        <input class="cursor-pointer" type="checkbox" name="product_status[]"
                               id="productStatus1" value="1" {{ in_array('1', request('product_status', [])) ? 'checked' : '' }}>
                        <label class="form-check-label fs-12 cursor-pointer" for="productStatus1">
                            {{ translate('Active') }}
                        </label>
                    </div>
                </div>
                <div class="col-sm-6">
                    <div class="d-flex gap-2">
                        <input class="cursor-pointer" type="checkbox" name="product_status[]"
                               id="productStatus2" value="0" {{ in_array('0', request('product_status', [])) ? 'checked' : '' }}>
                        <label class="form-check-label fs-12 cursor-pointer" for="productStatus2">
                            {{ translate('Inactive') }}
                        </label>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endif

@if(isset($filterSection) && in_array('brand', $filterSection) && isset($productBrands) && count($productBrands) > 0)
    <div class="p-12 p-sm-20 bg-section rounded mb-3 mb-sm-4 text-dark overflow-wrap-anywhere">
        <label for="" class="title-color">{{ translate('Brand') }}</label>
        <div class="bg-white rounded p-3">
            <div class="row g-3" id="load-more-filter-brands-view">
                @php($brandCount=0)
                @foreach($productBrands as $productBrand)
                    @if($brandCount < 8)
                        @php($brandCount++)
                    <div class="col-sm-6">
                        <div class="d-flex gap-2">
                            <input class="cursor-pointer" type="checkbox" name="filter_brand_ids[]"
                                   id="productBrandId{{ $productBrand['id'] }}" value="{{ $productBrand['id'] }}"
                                {{ in_array($productBrand['id'], request('filter_brand_ids', [])) ? 'checked' : '' }}>
                            <label class="form-check-label fs-12 cursor-pointer" for="productBrandId{{ $productBrand['id'] }}">
                                {{ $productBrand['name'] }}
                            </label>
                        </div>
                    </div>
                    @endif
                @endforeach

                <input type="hidden" name="filter_brand_old_ids" value="{{ json_encode(request('filter_brand_ids', [])) }}">
            </div>
        </div>
        @if(count($productBrands) > 8)
            <div class="col-12 text-center load-more-product-brands-container">
                <div class="my-2 mt-3">
                    <div class="spinner-border my-2 load-more-product-brands-spinner d-none" role="status">
                        <span class="visually-hidden"></span>
                    </div>
                </div>
                <a href="javascript:" class="text-info-dark fw-semibold load-more-product-brands"
                   data-route="{{ route('vendor.retail.products.load-more-brands') }}">
                    {{ translate('See More') }}
                </a>
            </div>
        @endif
    </div>
@endif

@if(isset($filterSection) && in_array('category', $filterSection) && isset($productCategories) && count($productCategories) > 0)
<div class="p-12 p-sm-20 bg-section rounded mb-3 mb-sm-20 overflow-wrap-anywhere">
    <label for="" class="form-label title-color">{{ translate('Category') }}</label>
    <div class="bg-white rounded p-3 pb-30 max-h-300 overflow-x-hidden overflow-y-auto">
        <div class="g-sm-3 g-1 row">
            <div class="col-sm-12">
                <ul class="category-collapse-wrap list-checked d-flex flex-column gap-4 mb-0" data-children-url="{{ $categoryChildrenUrl }}">
                    @foreach($productCategories as $productCategory)
                        <li @if($productCategory['sub_category_count'] > 0) data-has-children @endif>
                            @include('vendor-views.partials.product-filters._filter-category-row', [
                                'categoryId' => $productCategory['id'],
                                'categoryName' => $productCategory['name'],
                                'inputName' => 'filter_category_ids[]',
                                'isChecked' => in_array($productCategory['id'], request('filter_category_ids', [])),
                                'hasChildren' => $productCategory['sub_category_count'] > 0,
                                'isLeaf' => false,
                            ])
                            @if(count($productCategory['childes']) > 0)
                            <ul class="category-has-item list-checked ps-20" {!! in_array($productCategory['id'], request('filter_category_ids', [])) ? 'style="display: block"' : '' !!}>
                                @foreach($productCategory['childes'] as $productSubCategory)
                                <li @if($productSubCategory['sub_category_count'] > 0) data-has-children @endif>
                                    @include('vendor-views.partials.product-filters._filter-category-row', [
                                        'categoryId' => $productSubCategory['id'],
                                        'categoryName' => $productSubCategory['name'],
                                        'inputName' => 'filter_sub_category_ids[]',
                                        'isChecked' => in_array($productSubCategory['id'], request('filter_sub_category_ids', [])),
                                        'hasChildren' => $productSubCategory['sub_category_count'] > 0,
                                        'isLeaf' => false,
                                    ])
                                    @if(count($productSubCategory['childes']) > 0)
                                    <ul class="category-has-sub list-checked ps-20" {!! in_array($productSubCategory['id'], request('filter_sub_category_ids', [])) ? 'style="display: block"' : '' !!}>
                                        @foreach($productSubCategory['childes'] as $productSubSubCategory)
                                        <li>
                                            @include('vendor-views.partials.product-filters._filter-category-row', [
                                                'categoryId' => $productSubSubCategory['id'],
                                                'categoryName' => $productSubSubCategory['name'],
                                                'inputName' => 'filter_sub_sub_category_ids[]',
                                                'isChecked' => in_array($productSubSubCategory['id'], request('filter_sub_sub_category_ids', [])),
                                                'hasChildren' => false,
                                                'isLeaf' => true,
                                            ])
                                        </li>
                                        @endforeach
                                    </ul>
                                    @endif
                                </li>
                                @endforeach
                            </ul>
                            @endif
                        </li>
                    @endforeach
                    <template data-category-filter-level="1">
                        <ul class="category-has-item list-checked ps-20">
                            <li data-has-children>
                                @include('vendor-views.partials.product-filters._filter-category-row', [
                                    'categoryId' => '__ID__',
                                    'categoryName' => '',
                                    'inputName' => 'filter_sub_category_ids[]',
                                    'isChecked' => false,
                                    'hasChildren' => true,
                                    'isLeaf' => false,
                                ])
                            </li>
                        </ul>
                    </template>
                    <template data-category-filter-level="2">
                        <ul class="category-has-sub list-checked ps-20">
                            <li>
                                @include('vendor-views.partials.product-filters._filter-category-row', [
                                    'categoryId' => '__ID__',
                                    'categoryName' => '',
                                    'inputName' => 'filter_sub_sub_category_ids[]',
                                    'isChecked' => false,
                                    'hasChildren' => false,
                                    'isLeaf' => true,
                                ])
                            </li>
                        </ul>
                    </template>
                </ul>
            </div>
        </div>
    </div>
</div>
@endif

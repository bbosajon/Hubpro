@foreach($category_slider as $ke=>$all_category)
    <div class="swiper-slide align-items-start bg-white">
        <div class="flexible-grid md-down-1 gap-3 w-100 width-1fr">
            @foreach($all_category as $key=>$category)
                <div class="bg-light rounded p-4 min-w-0">
                    <div
                        class="d-flex flex-wrap justify-content-between gap-3 mb-3 align-items-start">
                        <div class="">
                            <h5 class="mb-1 text-truncate width--16ch">
                                <a href="{{ route('category-products', ['slug' => $category['slug']]) }}">
                                    {{ $category['name'] }}
                                </a>
                            </h5>
                            <div
                                class="text-muted">{{$category['product_count']}} {{translate('Products')}}</div>
                        </div>

                        <a href="{{ route('category-products', ['slug' => $category['slug']]) }}"
                        class="btn-link">
                            {{ translate('View All') }}
                            <i class="bi bi-chevron-right text-primary"></i>
                        </a>
                    </div>
                    <div class="find-what-you-need-items">
                        @foreach($category['childes'] as $sub_category)
                            <a href="{{ route('category-products', ['slug' => $sub_category['slug']]) }}"
                            class="d-flex flex-column gap-2 mb-3 align-items-center flex-shrink-0 flex-grow-0 overflow-hidden">
                                <div class="img-wrap bg-white rounded justify-content-center d-flex">
                                    <div class="floting-text">
                                    <span class="truncate text-center">
                                        <span>
                                            {{
                                                count($category['childes'])<4 && in_array($key, [0,1,2]) && !array_key_exists(++$key, $category['childes']) ?
                                                        ($sub_category['subCategoryProduct_count'] > 1 ? ($sub_category['subCategoryProduct_count']-1).'+' : $sub_category['subCategoryProduct_count'])
                                                : $sub_category['subCategoryProduct_count']
                                            }}
                                        </span>
                                        {{ translate('Products') }}
                                    </span>
                                    </div>
                                    <div
                                        class="ov-hidden rounded w-80px aspect-1">
                                        <img alt="{{ $sub_category['name'] }}" loading="lazy" class="dark-support img-fit"
                                            src="{{ getStorageImages(path: $sub_category['icon_full_url'], type:'category') }}">
                                    </div>
                                </div>
                                <div class="text-truncate text-center w-100">
                                    {{ $sub_category['name'] }}
                                </div>
                            </a>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
    </div>
@endforeach

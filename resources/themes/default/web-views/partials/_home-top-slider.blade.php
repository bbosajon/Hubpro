@if(count($bannerTypeMainBanner) > 0)
<section class="bg-transparent">
    <div class="container position-relative">
        <div class="row no-gutters position-relative rtl">
            @if ($heroCategories->count() > 0)
                <div class="col-xl-3 position-static d-none d-xl-block __top-slider-cate">
                    <div class="category-menu-wrap position-static">
                        <ul class="category-menu mt-0">
                            @foreach ($heroCategories as $category)
                                <li>
                                    <a href="{{ $categoryUrls[$category['slug']] }}">
                                        <span class="d-flex gap-10px justify-content-start align-items-center">
                                            <img loading="lazy" decoding="async" class="aspect-1 rounded-circle" width="20" height="20" src="{{ getStorageImages(path: $category?->icon_full_url, type: 'category') }}" alt="{{ $category['name'] }}">
                                            <span class="line--limit-2">{{ $category->name }}</span>
                                        </span>
                                    </a>
                                    @if ($category->childes->count() > 0)
                                        <div class="mega_menu z-2">
                                            @foreach ($category->childes as $subCategory)
                                                <div class="mega_menu_inner">
                                                    <h6>
                                                        <a href="{{ $categoryUrls[$subCategory['slug']] }}">{{ $subCategory->name }}</a>
                                                    </h6>
                                                    @foreach ($subCategory->childes as $subSubCategory)
                                                        <div>
                                                            <a href="{{ $categoryUrls[$subSubCategory['slug']] }}">{{ $subSubCategory->name }}</a>
                                                        </div>
                                                    @endforeach
                                                </div>
                                            @endforeach
                                        </div>
                                    @endif
                                </li>
                            @endforeach
                            <li class="text-center">
                                <a href="{{route('categories')}}" class="text-primary font-weight-bold justify-content-center text-capitalize view-all-btn-text">
                                    <span class="view-btn-text">{{ translate('View All') }}</span>
                                    <i class="czi-view-list"></i>
                                </a>
                            </li>
                        </ul>
                    </div>
                </div>
            @endif

            <div class="col-12 col-xl-9 __top-slider-images">
                <div class="{{Session::get('direction') === "rtl" ? 'pr-xl-2' : 'pl-xl-2'}}">
                    <div class="owl-theme owl-carousel hero-slider" data-loop="{{ count($bannerTypeMainBanner) > 1 ? 1 : 0 }}">
                        @foreach($bannerTypeMainBanner as $key=>$banner)
                            <a href="{{$banner['url']}}" class="d-block" target="_blank">
                                <img class="w-100 __slide-img __slide-img-170" alt="{{ translate('Banner') }}"
                                    src="{{ getStorageImages(path: $banner->photo_full_url, type: 'banner') }}"{!! $loop->first ? ' fetchpriority="high"' : '' !!}>
                            </a>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>
@endif

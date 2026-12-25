@if (count($final_category) > 0)
    <section>
        <div class="container">
            <div class="flexible-grid lg-down-1 gap-3">
                @if(isset($bannerTypeFooterBanner[0]))
                    <div class="col-12 d-sm-none">
                        <a href="{{ $bannerTypeFooterBanner[0]['url'] }}" class="ad-hover">
                            <img loading="lazy" class="dark-support rounded w-100 aspect-2" alt=""
                                src="{{ getStorageImages(path: $bannerTypeFooterBanner[0]['photo_full_url'], type:'banner') }}">
                        </a>
                    </div>
                @endif
                @if(auth('customer')->check() && count($order_again)>0)
                    <div class="bg-primary-light rounded p-3 d-none d-sm-block">
                        <h3 class="text-primary mb-3 mt-2 text-capitalize">{{ translate('Order again') }}</h3>
                        <p>{{ translate('Want to order your usuals') }}
                            ? {{ translate('Just reorder from your previous orders').'.' }}</p>

                        <div class="d-flex flex-wrap gap-3 custom-scrollbar height-26-5-rem ">
                            @foreach($order_again as $order)
                                <div class="card rounded-10 flex-grow-1">
                                    <div class="p-3">
                                        <h6 class="fs-12 text-primary mb-1">
                                            @if($order['order_status'] =='processing')
                                                {{ translate('Packaging') }}
                                            @elseif($order['order_status'] =='failed')
                                                {{ translate('Failed to deliver') }}
                                            @elseif($order['order_status'] == 'all')
                                                {{ translate('All') }}
                                            @else
                                                {{ translate(str_replace('_',' ',$order['order_status'])) }}
                                            @endif
                                        </h6>
                                        <div
                                            class="fs-10">{{ translate('On') }} {{date('d M Y',strtotime($order['updated_at']))}}</div>

                                        <div class="bg-light my-2 rounded-10 p-4">
                                            <div class="d-flex align-items-center justify-content-between gap-3">
                                                @foreach($order['details']->take(3) as $key=>$detail)
                                                    <div>
                                                        <img width="42" alt="{{ translate('Product') }}" class="dark-support rounded" loading="lazy"
                                                            src="{{ getStorageImages(path: $detail?->productAllStatus?->thumbnail_full_url ?? null, type: 'product') }}">
                                                    </div>
                                                @endforeach

                                                @if(count($order['details']) > 3)
                                                    <h6 class="fw-medium fs-12 text-center">
                                                        {{translate('+')}}{{ count($order['details'])-3 }} <br>
                                                        <a href="{{ route('account-order-details', ['id'=>$order['id']]) }}">{{ translate('More') }}</a>
                                                    </h6>
                                                @endif
                                            </div>
                                        </div>

                                        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
                                            <div class="">
                                                <h6 class="fs-10 mb-2">
                                                    <a href="{{ route('account-order-details', ['id' => $order['id']]) }}">{{ translate('Order ID').':'.' ' .'#' }}
                                                        {{ $order['id'] }}
                                                    </a>
                                                </h6>
                                                <h6 class="text-capitalize">{{ translate('Final total').':' }}
                                                    {{ webCurrencyConverter($order['order_amount']) }}</h6>
                                            </div>
                                            @if($order?->order_status=='delivered' &&  $order?->order_type == 'default_type')
                                                <a href="javascript:" data-order-id="{{ $order['id'] }}" data-action="{{ route('cart.order-again') }}"
                                                   class="btn btn-primary order-again">{{ translate('Order again') }}</a>
                                            @endif
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @else
                    <div class="d-none d-sm-block">
                        @if($bannerTypeSidebarBanner)
                            <a href="{{ $bannerTypeSidebarBanner['url'] }}">
                                <img loading="lazy" decoding="async" alt="" class="dark-support rounded w-100"
                                    src="{{ getStorageImages(path: $bannerTypeSidebarBanner['photo_full_url'],type:'banner') }}">
                            </a>
                        @else
                            <img loading="lazy" decoding="async" src="{{ theme_asset('assets/img/top-side-banner-placeholder.png') }}"
                                class="dark-support rounded w-100" alt="">
                        @endif
                    </div>
                @endif

                <div class="card">
                    <div class="p-3 p-sm-4">
                        <div class="d-flex flex-wrap justify-content-between gap-3 mb-3 mb-sm-4">
                            <h2 class="text-capitalize">
                                <span class="text-primary">{{translate('Find')}}</span> {{translate('What you need')}}
                            </h2>
                            <div class="swiper-nav d-flex gap-2 align-items-center">
                                <div
                                    class="swiper-button-prev find-what-you-need-nav-prev position-static rounded-10"></div>
                                <div
                                    class="swiper-button-next find-what-you-need-nav-next position-static rounded-10"></div>
                            </div>
                        </div>
                        <div class="swiper-container" data-find-what-you-need-url="{{ $findWhatYouNeedUrl }}" data-find-what-you-need-last-page="{{ $findWhatYouNeedLastPage }}">
                            <div class="position-relative d-md-none">
                                <div class="swiper" data-find-what-you-need-slides="slides" data-swiper-loop="true" data-swiper-margin="16"
                                    data-swiper-speed="2000" data-swiper-pagination-el="null"
                                    data-swiper-navigation-next=".find-what-you-need-nav-next"
                                    data-swiper-navigation-prev=".find-what-you-need-nav-prev">
                                    <div class="swiper-wrapper">
                                        @include('theme-views.partials._find-what-you-need-slides')
                                    </div>
                                </div>
                            </div>
                            <div class="position-relative d-none d-md-block">
                                <div class="swiper" data-find-what-you-need-slides="slider_slides" data-swiper-loop="true" data-swiper-margin="16"
                                    data-swiper-speed="2000" data-swiper-pagination-el="null"
                                    data-swiper-navigation-next=".find-what-you-need-nav-next"
                                    data-swiper-navigation-prev=".find-what-you-need-nav-prev">
                                    <div class="swiper-wrapper">
                                        @include('theme-views.partials._find-what-you-need-slider-slides')
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                @if($random_coupon && count($random_coupon) > 0)
                    <div class="col-12 d-sm-none">
                        <div class="bg-primary-light rounded p-3 mt-lg-3">
                            <div class="d-flex justify-content-between align-items-center gap-2">
                                <h3 class="text-primary my-3 text-capitalize">{{ translate('Happy Club') }}</h3>
                            </div>
                            <p>{{ translate('Collect coupons from stores and apply them to get special discounts') }}</p>

                            <div class="d-flex flex-wrap gap-3">
                                @foreach($random_coupon as $coupon)
                                    <div class="club-card card custom-border-color hover-shadow flex-grow-1 click-to-copy-code" data-copy-code="{{ $coupon->code }}" data-copy-message="{{ translate('Coupon copied') }}">
                                        <div class="d-flex flex-column gap-2 p-3">
                                            <h5 class="d-flex gap-2 align-items-center">
                                                @if($coupon->coupon_type == 'free_delivery')
                                                    {{ translate('Free delivery') }}
                                                    <img src="{{ theme_asset('assets/img/svg/delivery-car.svg') }}" alt=""
                                                        class="svg">
                                                @else
                                                    {{ $coupon->discount_type == 'amount' ? webCurrencyConverter($coupon->discount) : $coupon->discount.'%' .' '.translate('OFF')}}
                                                    <img src="{{ theme_asset('assets/img/svg/dollar.svg') }}" alt=""
                                                        class="svg">
                                                @endif
                                            </h5>
                                            <h6 class="fs-12">
                                                <span class="text-muted">{{ translate('For') }}</span>
                                                <span class="text-uppercase ">
                                                @if($coupon->seller_id == '0')
                                                        {{ translate('All shops') }}
                                                    @elseif($coupon->seller_id == NULL)
                                                        {{getInHouseShopConfig(key:'name') }}
                                                        @include('theme-views.partials._verified-badge', ['isVerified' => isInHouseShopVerified(), 'size' => 14])
                                                    @else
                                                        <a class="shop-name" href="{{isset($coupon->seller->shop) ? route('vendor-shop',['slug'=>$coupon->seller->shop['slug']]) : 'javascript:'}}">
                                                            {{ isset($coupon->seller->shop) ? $coupon->seller->shop->name : translate('Not found') }}
                                                            @include('theme-views.partials._verified-badge', ['isVerified' => $coupon->hasVerifiedShopBadge(), 'size' => 14])
                                                        </a>
                                                    @endif
                                            </span>
                                            </h6>
                                            <h6 class="text-primary fs-12">{{ translate('Code') }}: {{ $coupon->code }}</h6>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                @else
                    <div class="col-12 d-sm-none">
                        @if($bannerTypeTopSideBanner)
                            <a href="{{ $bannerTypeTopSideBanner['url'] }}">
                                <img loading="lazy" decoding="async" alt="" class="dark-support rounded w-100"
                                    src="{{ getStorageImages(path: ($bannerTypeTopSideBanner ? $bannerTypeTopSideBanner->photo_full_url : null), type:'banner', source: theme_asset('assets/img/top-side-banner-placeholder.png')) }}">
                            </a>
                        @else
                            <img loading="lazy" decoding="async" src="{{ theme_asset('assets/img/top-side-banner-placeholder.png') }}"
                                class="dark-support rounded w-100" alt="">
                        @endif
                    </div>
                @endif
            </div>
        </div>
    </section>
@endif

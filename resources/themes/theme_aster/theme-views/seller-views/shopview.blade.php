@php use App\Utils\Helpers; @endphp
@extends('theme-views.layouts.app')

@section('title',translate('Shop Page').' | '.$web_config['company_name'].' '.translate('eCommerce'))

@push('css_or_js')
    @if($shopInfoArray['author_type'] != "admin")
        <meta property="og:image" content="{{ $shopInfoArray['image_full_url']['path'] }}"/>
        <meta property="og:title" content="{{ $shopInfoArray['name']}} "/>
        <meta property="og:url" content="{{route('vendor-shop',['slug' => $shopInfoArray['slug']])}}">
    @else
        <meta property="og:image" content="{{ getStorageImages(path: getInHouseShopConfig(key: 'image_full_url'), type: 'shop') }}"/>
        <meta property="og:title" content="{{ $shopInfoArray['name']}} "/>
        <meta property="og:url" content="{{route('vendor-shop',['slug' => $shopInfoArray['slug']])}}">
    @endif

  @if($shopInfoArray['author_type'] != "admin")
        <meta property="twitter:card" content="{{$shopInfoArray['image_full_url']['path']}}"/>
        <meta property="twitter:title" content="{{route('vendor-shop',['slug' => $shopInfoArray['slug']])}}"/>
        <meta property="twitter:url" content="{{route('vendor-shop',['slug' => $shopInfoArray['slug']])}}">
    @else
        <meta property="twitter:card" content="{{ getStorageImages(path: getInHouseShopConfig(key: 'image_full_url'), type: 'shop') }}"/>
        <meta property="twitter:title" content="{{route('vendor-shop',['slug' => $shopInfoArray['slug']])}}"/>
        <meta property="twitter:url" content="{{route('vendor-shop',['slug' => $shopInfoArray['slug']])}}">
    @endif

    <meta property="og:description" content="{{ $web_config['meta_description'] }}">
    <meta property="twitter:description" content="{{ $web_config['meta_description'] }}">
@endpush
@section('content')
    <main class="main-content d-flex flex-column gap-3 py-3">

        @include("theme-views.seller-views.partials._shop-main-banner-section", ['shopInfoArray' => $shopInfoArray])

        @include("theme-views.seller-views.partials._shop-featured-products", ['featuredProductsList' => $featuredProductsList])

        <section>
            <div class="container">

                <form method="POST" action="{{ route('vendor-shop', ['slug'=> $slug]) }}" class="product-list-filter">
                    @csrf
                    <input hidden name="offer_type" value="{{ $data['offer_type'] }}">

                    @include('theme-views.product.partials._product-list-header', [
                        'pageTitleContent' => translate('Search Product'),
                        'pageProductsCount' => formatListTotal($products),
                        'pageProductsShow' => true,
                        'searchBarSection' => true,
                        'sortBySection' => true,
                        'showProductsFilter' => true,
                    ])

                    <div class="flexible-grid lg-down-1 gap-3 width--16rem">
                        <div class="card filter-toggle-aside mb-5">
                            <div class="d-flex d-lg-none pb-0 p-3 justify-content-end">
                                <button class="filter-aside-close border-0 bg-transparent">
                                    <i class="bi bi-x-lg"></i>
                                </button>
                            </div>
                            <div class="card-body d-flex flex-column gap-4">
                                @include('theme-views.product.partials._filter-product-type')
                                @include('theme-views.product.partials._filter-product-price')
                                @include('theme-views.product.partials._filter-product-categories', [
                                    'productCategories' => $categories,
                                    'dataFrom' => 'shop-view',
                                    'shopSlug' => $shopInfoArray['slug'],
                                ])
                                @include('theme-views.product.partials._filter-product-brands', [
                                    'productBrands' => $activeBrands,
                                    'dataFrom' => 'shop-view',
                                    'shopSlug' => $shopInfoArray['slug'],
                                ])
                                @include('theme-views.product.partials._filter-publishing-houses', [
                                    'productPublishingHouses' => $shopPublishingHouses,
                                    'dataFrom' => 'shop-view',
                                    'shopSlug' => $shopInfoArray['slug'],
                                ])
                                @include('theme-views.product.partials._filter-product-authors', [
                                    'productAuthors' => $digitalProductAuthors,
                                    'dataFrom' => 'shop-view',
                                    'shopSlug' => $shopInfoArray['slug'],
                                ])

                                @include('theme-views.product.partials._filter-product-reviews', [
                                    'productRatings' => $ratings,
                                    'selectedRatings' => $selectedRatings
                                ])
                            </div>
                        </div>

                        <div class="">
                            <div class="d-flex flex-wrap flex-lg-nowrap align-items-start justify-content-between gap-3 mb-2">

                                <div class="d-flex flex-wrap flex-md-nowrap align-items-center justify-content-between gap-2 gap-md-3 flex-grow-1">
                                    <div class="nav nav-nowrap gap-3 gap-xl-4 {{ $stockClearanceProducts > 0 ? 'nav--tabs' : ''}}">
                                        <a href="{{ route('vendor-shop',['slug' => $slug]) }}" class="text-capitalize {{ request('offer_type') != 'clearance_sale' ? 'active' : '' }}">{{ translate('All products') }}</a>
                                        @if($stockClearanceSetup && $stockClearanceProducts > 0)
                                            <a href="{{ route('vendor-shop',['slug' => $slug, 'offer_type' => 'clearance_sale']) }}" class="text-capitalize {{ request('offer_type') == 'clearance_sale' ? 'active' : '' }}">{{ translate('Clearance Sale') }}</a>
                                        @endif
                                    </div>

                                    <ul class="product-view-option option-select-btn align-items-center gap-3">
                                        <li>
                                            <label>
                                                <input type="radio" name="product_view" value="grid-view" hidden=""
                                                    {{(!session('product_view_style') || session('product_view_style') == 'grid-view' ? 'checked' : '' )}}>
                                                <span class="py-2 d-flex align-items-center gap-2 text-capitalize"><i
                                                        class="bi bi-grid-fill"></i> {{translate('Grid view')}}</span>
                                            </label>
                                        </li>
                                        <li>
                                            <label>
                                                <input type="radio" name="product_view" value="list-view" hidden=""
                                                    {{(session('product_view_style') == 'list-view'?'checked':'')}}>
                                                <span class="py-2 d-flex align-items-center gap-2 text-capitalize"><i
                                                        class="bi bi-list-ul"></i> {{translate('List view')}}</span>
                                            </label>
                                        </li>
                                    </ul>
                                    <button class="toggle-filter square-btn btn btn-outline-primary rounded d-lg-none">
                                        <i class="bi bi-funnel"></i>
                                    </button>
                                </div>
                            </div>
                            @php($decimal_point_settings = getWebConfig(name: 'decimal_point_settings'))
                            <div id="ajax-products-view">
                                @include('theme-views.product._ajax-products',['products'=>$products,'decimal_point_settings'=>$decimal_point_settings])
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        </section>
    </main>

    <span id="filter-url" data-url="{{ route('vendor-shop', ['slug' => $slug]) }}"></span>
    <span id="product-view-style-url" data-url="{{route('product-view-style.update')}}"></span>
    <span id="shop-follow-url" data-url="{{route('vendor-shop.follow')}}"></span>
@endsection

@push('script')
    <script src="{{ theme_asset(path: 'assets/js/product-view.js') }}" defer></script>
    <script src="{{ theme_asset(path: 'assets/js/product-filter-options.js') }}" defer></script>
@endpush

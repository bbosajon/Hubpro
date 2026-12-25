 <div class="d-flex flex-column gap-10px">
        @foreach($wishlists as $key=>$wishlist)
            @php($product = $wishlist->productFullInfo)
            @if( $wishlist->productFullInfo)
                @php($wholesaleCard = ($wholesaleWishlistCards ?? [])[$product->id] ?? null)
                <div class="wishlist-item" id="row_id{{$product->id}}">
                    <div class="wishlist-img position-relative">
                        <a href="{{ $wholesaleCard['url'] ?? route('product', $product->slug) }}" class="d-block h-100 rounded">
                            <img loading="lazy" decoding="async" class="__img-full"
                                 src="{{ getStorageImages(path: $product->thumbnail_full_url, type: 'product') }}"
                                 alt="{{ translate('Wishlist') }}">
                        </a>

                        @if($wholesaleCard && $wholesaleCard['discount_label'])
                            <span class="for-discount-value px-1 font-bold fs-13 direction-ltr">
                                {{ $wholesaleCard['discount_label'] }}
                            </span>
                        @elseif(!$wholesaleCard && $product->discount_value > 0)
                            <span class="for-discount-value px-1 font-bold fs-13 direction-ltr">
                                -{{ $product->discount_label }}
                            </span>
                        @endif

                    </div>
                    <div class="wishlist-cont align-items-end align-items-sm-center">
                        <div class="wishlist-text">
                            <div class="font-name">
                                <a class="fs-12 font-semibold line-height-16" href="{{ $wholesaleCard['url'] ?? route('product', $product['slug']) }}">{{$product['name']}}</a>
                            </div>
                            @if($brand_setting && $product->product_type != 'digital' && $product->brand)
                                <span class="sellerName fs-12">
                                {{ translate('Brand') }} :
                                <a href="{{ route('brand-products', ['slug' => $product->brand['slug']]) }}"
                                   class="text-base text-primary hover:underline">
                                    {{ $product->brand['name'] ?? '' }}
                                </a>
                            </span>
                            @endif

                            <div class=" mt-sm-1">
                                <span class="font-weight-bold amount text-dark price-range d-flex align-items-center gap-2">
                                    @if($wholesaleCard)
                                        <span class="flash-product-price text-dark fw-semibold">
                                            {{ $wholesaleCard['price_label'] }}
                                        </span>
                                        @if($wholesaleCard['original_price_label'])
                                            <del class="category-single-product-price">
                                                {{ $wholesaleCard['original_price_label'] }}
                                            </del>
                                        @endif
                                    @else
                                        <span class="flash-product-price text-dark fw-semibold">
                                            {{ $product->discounted_unit_price_label }}
                                        </span>
                                        @if($product->discount_value > 0)
                                            <del class="category-single-product-price">
                                                {{ webCurrencyConverter(amount: $product->display_unit_price)}}
                                            </del>
                                        @endif
                                    @endif
                                </span>
                            </div>
                        </div>
                        <div class="d-flex gap-2">
                            @if($wholesaleCard && $wholesaleCard['add_to_cart']['requires_selection'])
                                <a href="{{ $wholesaleCard['url'] }}" class="remove--icon bg-white"
                                   title="{{ translate('Add To Cart') }}">
                                    <i class="fi fi-sr-shopping-cart web-text-primary d-flex"></i>
                                </a>
                            @elseif($wholesaleCard)
                                <button type="button" class="remove--icon bg-white"
                                        data-wholesale-wishlist-add-to-cart
                                        data-action="{{ $wholesaleCard['add_to_cart']['action'] }}"
                                        data-product-id="{{ $wholesaleCard['add_to_cart']['product_id'] }}"
                                        data-quantity="{{ $wholesaleCard['add_to_cart']['quantity'] }}"
                                        data-variation="{{ $wholesaleCard['add_to_cart']['variation'] }}"
                                        data-failure-message="{{ translate('Something went wrong') }}"
                                        title="{{ translate('Add To Cart') }}">
                                    <i class="fi fi-sr-shopping-cart web-text-primary d-flex"></i>
                                </button>
                            @endif
                            <a href="javascript:" class="remove--icon function-remove-wishList" data-id="{{ $product['id'] }}">
                                <i class="fa fa-heart web-text-primary mt-1px"></i>
                            </a>
                        </div>

                    </div>
                </div>
            @else
                <span class="badge badge-danger">{{ translate('Item removed') }}</span>
            @endif
        @endforeach
    </div>

    @if($wishlists->count()==0)
        <div class="d-flex justify-content-center align-items-center h-100">
            <div class="login-card w-100 border-0 shadow-none">
                <div class="text-center py-3 text-capitalize">
                    <img loading="lazy" decoding="async" src="{{ theme_asset(path: 'public/assets/front-end/img/icons/wishlist-empty-state.svg') }}" alt="" class="mb-4" width="70">
                    @if(($searchValue ?? '') !== '')
                        <h5 class="fs-14 text-muted">{{ translate('No product found') }}</h5>

                        <a href="{{ $searchAction }}" class="text-capitalize btn btn--primary btn-sm font-weight-bolder mt-3">
                            {{ translate('Clear search') }}
                        </a>
                    @else
                        <h5 class="fs-14 text-muted">{{ translate('You have not added any product to wishlist yet') }}!</h5>

                        <a href="{{ $wishlistExploreUrl ?? route('products') }}" class="text-capitalize btn btn--primary btn-sm font-weight-bolder mt-3">
                            {{ translate('Explore more') }}
                        </a>
                    @endif
                </div>
            </div>
        </div>
    @endif

<div class="card-footer border-0">{{ $wishlists->links() }}</div>

@if($wholesaleWishlistCartScript ?? null)
    @push('script')
        <script src="{{ $wholesaleWishlistCartScript }}"></script>
    @endpush
@endif

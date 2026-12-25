@if (count($products) > 0)
    @foreach ($products as $key => $product)
        <div 
            class="select-order-edit-product-item @if($product->product_type == 'digital') disabled @endif" 
            data-product-id="{{ $product['id'] }}" data-order-id="{{ $orderId }}">
            <div>
                <div
                    class="media gap-3 p-3 rounded cursor-pointer justify-content-between align-items-center flex-wrap flex-xl-nowrap"
                    data-id="1">
                    <div class="d-flex align-items-center gap-3">
                        <img class="avatar avatar-xl border rounded border object-fit-cover" width="75"
                             src="{{ getStorageImages(path:$product->thumbnail_full_url , type: 'backend-basic') }}"
                             alt="">
                        <div class="media-body d-flex flex-column gap-1">
                            <h6 class="product-id" hidden>{{ $product['id'] }}</h6>
                            <div class="d-flex gap-2 align-items-center mb-1">
                                <h4 class="mb-0 product-name line-1 text-start">
                                    {{ $product['name'] }}
                                </h4>
                                @if($product->product_type == 'digital')
                                    <span class="flex-shrink-0 fs-12 text-danger bg-danger bg-opacity-10 fw-medium px-2 py-1 rounded-pill">{{ translate('Unable to add') }}</span>
                                @endif
                            </div>
                            <div class="fs-12 text-dark gap-1">
                                <div class="border-between wrap">
                                    <span class="parent">
                                        <span class="opacity-75">
                                            {{ translate('Price') }}:
                                        </span>
                                        <strong>{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $product->unit_price-(getProductDiscount(product: $product, price: $product->unit_price))), currencyCode: getCurrencyCode()) }}
                                        </strong>
                                         @if($product->discount > 0)
                                            <del class="opacity-75">
                                            {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $product->unit_price), currencyCode: getCurrencyCode()) }}
                                        </del>
                                        @endif
                                    </span>
                                    @if($product->product_type != 'digital')
                                        <span class="parent">
                                            <span class="opacity-75">
                                                {{ translate('Stock') }}:
                                            </span>
                                            {{ $product->current_stock }}
                                        </span>
                                    @endif
                                </div>
                                <div class="border-between wrap">
                                    <span class="parent"><span class="opacity-75">
                                        {{ translate('Category') }} :
                                    </span>
                                        {{ isset($product->category) ? $product->category->name : translate('Not found') }}
                                    </span>
                                    <span class="parent">
                                        @if($product?->product_type !== 'digital')
                                            <span class="opacity-75"> {{ translate('Brand') }}:</span>
                                                {{ isset($product->brand) ? $product?->brand?->name : translate('Not found') }}
                                            </span>
                                        @endif

                                        <span class="opacity-75">
                                            {{ translate('Shop') }}:
                                        </span><span class="parent text-primary">
                                        {{ isset($product->seller) ? (($product->added_by === 'admin') ? getInHouseShopConfig(key: 'name') : $product->seller->shop->name) : translate('Not found') }}
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    @endforeach
@else
    <div class="text-center p-4">
        <img class="mb-3 w-60" src="{{ dynamicAsset(path: 'public/assets/back-end/img/empty-state-icon/default.png')}}"
             alt="{{ translate('Image description')}}">
        <p class="mb-0">{{ translate('No Product Found')}}</p>
    </div>
@endif

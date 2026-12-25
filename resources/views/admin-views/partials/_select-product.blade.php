@if(isset($selectedProducts))
    @foreach($selectedProducts as $key=>$product)
    <div class="select-product-item media gap-3 p-2 align-items-center border rounded position-relative">
        <input type="text" class="product_id" name="product_id[]" value="{{$product['id']}}" required hidden>
        <img class="avatar avatar-xl border rounded object-fit-cover" width="75" src="{{ getStorageImages(path:$product->thumbnail_full_url , type: 'backend-basic') }}" alt="">
        <div class="media-body d-flex flex-column gap-1">
            <div>
                <h5 class="mb-1 product-name">{{$product['name']}}</h5>
            </div>
            <div class="fs-10">{{translate('Price').' '.':'.' '}} <span>{{setCurrencySymbol(usdToDefaultCurrency(amount: $product['unit_price']))}}</span></div>
            @if ($product->added_by === \App\Services\New\ProductService::ADDED_BY_SELLER)
                <div class="fs-10">{{translate('Shop').' '.':'.' '}} <span class="text-primary">{{ $product?->seller?->shop?->name ?? translate('Not found') }}</span></div>
            @else
                <div class="fs-10">{{translate('Shop').' '.':'.' '}} <span class="text-primary">{{getInHouseShopConfig(key:'name')}}</span></div>
            @endif
        </div>
        <button class="remove-selected-product" type="button" data-product-id="{{$product['id']}}">
            <i class="fi fi-sr-circle-xmark"></i>
        </button>
    </div>
    @endforeach
@endif

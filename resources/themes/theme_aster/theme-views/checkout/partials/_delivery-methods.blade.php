@php($shippingMethodResponsibility = getWebConfig(name: 'shipping_method'))
@php($checkoutCart = \App\Utils\CartManager::getCartListGroupQuery(type: 'checked'))

@if($checkoutCart->isNotEmpty())
    <div class="card mt-3" id="checkout-delivery-methods">
        <div class="card-body">
            <h5 class="mb-1 text-capitalize">{{ translate('Delivery method') }}</h5>
            <p class="text-muted fs-13 mb-3">{{ translate('Choose how each shop should deliver your order.') }}</p>
            @foreach($checkoutCart as $checkoutGroup)
                @php($checkoutItem = $checkoutGroup->first())
                @php($checkoutType = ($shippingMethodResponsibility == 'inhouse_shipping' || $checkoutItem->seller_is == 'admin')
                    ? ($cartAdminShipping->shipping_type ?? 'order_wise')
                    : (($cartSellerShippingTypes[$checkoutItem->seller_id] ?? null)?->shipping_type ?? 'order_wise'))
                @php($checkoutOptions = $cartShippingMethods[$checkoutItem->seller_id.'|'.$checkoutItem->seller_is] ?? collect())
                @php($checkoutChoice = $cartChosenShippings[$checkoutItem->cart_group_id] ?? null)
                @if($checkoutType == 'order_wise' && $checkoutOptions->isNotEmpty())
                    <div class="mb-3">
                        <label class="form-label fw-semibold" for="checkout-shipping-{{ $checkoutItem->cart_group_id }}">
                            {{ $checkoutItem->seller_is == 'admin' ? getInHouseShopConfig(key: 'name') : ($cartShops[$checkoutItem->seller_id]->name ?? translate('Shop')) }}
                        </label>
                        <select class="form-control action-set-shipping-id"
                                id="checkout-shipping-{{ $checkoutItem->cart_group_id }}"
                                data-product-id="{{ $checkoutItem->cart_group_id }}">
                            <option value="">{{ translate('Choose delivery method') }}</option>
                            @foreach($checkoutOptions as $checkoutOption)
                                <option value="{{ $checkoutOption->id }}" @selected($checkoutChoice?->shipping_method_id == $checkoutOption->id)>
                                    {{ $checkoutOption->title }} ({{ $checkoutOption->duration }}) — {{ webCurrencyConverter(amount: $checkoutOption->cost) }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                @elseif($checkoutType != 'order_wise')
                    <div class="d-flex justify-content-between mb-3">
                        <span>{{ translate('Delivery cost') }}</span>
                        <strong>{{ webCurrencyConverter(amount: $checkoutGroup->where('product_type', 'physical')->sum('shipping_cost')) }}</strong>
                    </div>
                @endif
            @endforeach
        </div>
    </div>
@endif

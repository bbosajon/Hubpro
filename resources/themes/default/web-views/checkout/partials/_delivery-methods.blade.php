@php($shippingMethodResponsibility = getWebConfig(name: 'shipping_method'))
@php($checkoutCart = \App\Utils\CartManager::getCartListGroupQuery(type: 'checked'))

@if($checkoutCart->isNotEmpty())
    <section class="co-card mt-3" id="checkout-delivery-methods">
        <div class="co-card__head">
            <div class="co-card__lead">
                <span class="co-card__badge">{{ ++$sectionNumber }}</span>
                <div>
                    <h2 class="co-card__title">{{ translate('Delivery method') }}</h2>
                    <p class="co-card__note">{{ translate('Choose how each shop should deliver your order.') }}</p>
                </div>
            </div>
        </div>
        <div class="co-card__body">
            @foreach($checkoutCart as $checkoutGroup)
                @php($checkoutItem = $checkoutGroup->first())
                @php($checkoutType = ($shippingMethodResponsibility == 'inhouse_shipping' || $checkoutItem->seller_is == 'admin')
                    ? ($cartAdminShipping->shipping_type ?? 'order_wise')
                    : (($cartSellerShippingTypes[$checkoutItem->seller_id] ?? null)?->shipping_type ?? 'order_wise'))
                @php($checkoutOptions = $cartShippingMethods[$checkoutItem->seller_id.'|'.$checkoutItem->seller_is] ?? collect())
                @php($checkoutChoice = $cartChosenShippings[$checkoutItem->cart_group_id] ?? null)

                @if($checkoutType == 'order_wise' && $checkoutOptions->isNotEmpty())
                    <div class="co-field mb-3">
                        <label class="co-label" for="checkout-shipping-{{ $checkoutItem->cart_group_id }}">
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
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <span class="co-label mb-0">{{ translate('Delivery cost') }}</span>
                        <strong>{{ webCurrencyConverter(amount: $checkoutGroup->where('product_type', 'physical')->sum('shipping_cost')) }}</strong>
                    </div>
                @endif
            @endforeach
        </div>
    </section>
@endif

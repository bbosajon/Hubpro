@php($shippingMethodResponsibility = getWebConfig(name: 'shipping_method'))
@php($checkoutCart = \App\Utils\CartManager::getCartListGroupQuery(type: 'checked'))
@php($deliveryOptions = \App\Models\DeliveryOption::active()->get())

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
                                    {{ $checkoutOption->title }} ({{ $checkoutOption->duration }}) – {{ webCurrencyConverter(amount: $checkoutOption->cost) }}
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

            {{-- ── Delivery Options (Instant / Door / Pickup etc.) ── --}}
            @if($deliveryOptions->isNotEmpty())
                <div class="co-delivery-options mt-3">
                    <p class="co-label mb-2">{{ translate('Select a delivery type') }}</p>

                    @foreach($deliveryOptions as $do)
                        @php($arrival = $do->estimatedArrival())
                        @php($secondsLeft = $do->secondsUntilCutoff())

                        <label class="co-delivery-option-card"
                               for="do-{{ $do->id }}"
                               data-seconds-left="{{ $secondsLeft }}"
                               data-option-id="{{ $do->id }}"
                               data-option-cost="{{ $do->cost }}">
                            <div class="co-delivery-option-card__radio">
                                <input type="radio"
                                       name="delivery_option_id"
                                       id="do-{{ $do->id }}"
                                       value="{{ $do->id }}"
                                       data-cost="{{ $do->cost }}"
                                       class="delivery-option-radio">
                            </div>
                            <div class="co-delivery-option-card__icon">
                                <i class="tio-delivery-fast fs-24"></i>
                            </div>
                            <div class="co-delivery-option-card__body flex-grow-1">
                                <div class="d-flex justify-content-between align-items-start gap-2">
                                    <div>
                                        <strong class="fs-14">{{ $do->name }}</strong>
                                        @if($do->description)
                                            <span class="text-muted fs-12 ms-1">— {{ $do->description }}</span>
                                        @endif
                                    </div>
                                    <span class="fw-bold text-primary text-nowrap">
                                        {{ $do->cost > 0 ? webCurrencyConverter(amount: $do->cost) : translate('Free') }}
                                    </span>
                                </div>
                                <p class="mb-0 mt-1 fs-12 text-muted">
                                    {{ translate('Ready for delivery on') }}
                                    <strong class="text-dark">{{ $arrival->translatedFormat('D, d M') }}</strong>
                                    @if($arrival->isToday())
                                        {{ translate('today') }}
                                    @elseif($arrival->isTomorrow())
                                        {{ translate('tomorrow') }}
                                    @endif
                                    {{ translate('by') }}
                                    <strong class="text-dark">{{ $arrival->format('h:i A') }}</strong>

                                    @if($secondsLeft > 0)
                                        — {{ translate('if you order within') }}
                                        <span class="do-countdown fw-bold text-danger"
                                              data-seconds="{{ $secondsLeft }}"></span>
                                    @endif
                                </p>
                            </div>
                        </label>
                    @endforeach
                </div>
            @endif
        </div>
    </section>
@endif

@push('page_css')
<style>
.co-delivery-option-card {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    border: 2px solid #e8e8e8;
    border-radius: 10px;
    padding: 14px 16px;
    margin-bottom: 10px;
    cursor: pointer;
    transition: border-color .2s, background .2s;
    background: #fff;
}
.co-delivery-option-card:has(input:checked),
.co-delivery-option-card.selected {
    border-color: var(--primary, #f07201);
    background: #fff8f2;
}
.co-delivery-option-card__radio {
    padding-top: 2px;
}
.co-delivery-option-card__icon {
    color: var(--primary, #f07201);
    line-height: 1;
    font-size: 22px;
    min-width: 28px;
    padding-top: 2px;
}
</style>
@endpush

@push('script')
<script>
"use strict";
(function () {
    // --- countdown timers ---
    document.querySelectorAll('.do-countdown').forEach(function (el) {
        var secs = parseInt(el.dataset.seconds, 10);
        if (!secs || secs <= 0) { el.closest('span')?.remove(); return; }

        function fmt(s) {
            var h = Math.floor(s / 3600),
                m = Math.floor((s % 3600) / 60),
                sc = s % 60;
            if (h > 0) return h + 'hrs ' + (m > 0 ? m + 'mins' : '');
            if (m > 0) return m + 'mins ' + (sc > 0 ? sc + 'secs' : '');
            return sc + 'secs';
        }

        el.textContent = fmt(secs);

        var timer = setInterval(function () {
            secs--;
            if (secs <= 0) {
                clearInterval(timer);
                // when cutoff passes, hide the "order within" prompt
                var wrapper = el.closest('p');
                if (wrapper) {
                    var orderWithin = wrapper.querySelector('[data-seconds]')?.closest('span');
                    if (orderWithin) orderWithin.textContent = '';
                }
            } else {
                el.textContent = fmt(secs);
            }
        }, 1000);
    });

    // --- highlight selected card ---
    document.querySelectorAll('.delivery-option-radio').forEach(function (radio) {
        radio.addEventListener('change', function () {
            document.querySelectorAll('.co-delivery-option-card').forEach(function (c) {
                c.classList.remove('selected');
            });
            this.closest('.co-delivery-option-card')?.classList.add('selected');
        });
    });
})();
</script>
@endpush

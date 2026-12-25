@extends('theme-views.layouts.app')

@section('title', translate('Payment Details') . ' | ' . $web_config['company_name'] . ' ' . translate('eCommerce'))

@section('content')
    <main class="main-content d-flex flex-column gap-3 py-3 mb-5">
        <div class="container">
            <h4 class="text-center mb-3 text-capitalize">{{ translate('Payment Details') }}</h4>
            <div class="row payment-method-list-page">
                <div class="col-lg-8 mb-3 mb-lg-0">
                    <div class="card h-100">
                        <div class="card-body  px-sm-4">
                            <div class="d-flex justify-content-center mb-30">
                                <ul class="cart-step-list">
                                    <li class="done cursor-pointer get-view-by-onclick" data-link="{{ route('shop-cart') }}">
                                        <span><i class="bi bi-check2"></i></span> {{ translate('Cart') }}
                                    </li>
                                    <li class="done cursor-pointer get-view-by-onclick text-capitalize"
                                        data-link="{{ route('checkout-details') }}">
                                        <span><i class="bi bi-check2"></i></span> {{ translate('Shipping details') }}
                                    </li>
                                    <li class="current"><span><i class="bi bi-check2"></i></span> {{ translate('Payment') }}
                                    </li>
                                </ul>
                            </div>

                            @if (!$activeMinimumMethods)
                                <div class="d-flex justify-content-center py-5 align-items-center">
                                    <div class="text-center">
                                        <img loading="lazy" decoding="async" src="{{ theme_asset(path: 'assets/img/not_found.png') }}" alt=""
                                             class="mb-4" width="70">
                                        <h5 class="fs-14 text-muted">
                                            {{ translate('Payment methods are not available at this time.') }}</h5>
                                    </div>
                                </div>
                            @else
                                <h5 class="mb-4 text-capitalize">{{ translate('Payment Information') }}</h5>

                                <div class="mb-30">
                                    <ul class="option-select-btn d-grid flex-wrap gap-3">
                                        @if ($cashOnDeliveryBtnShow && $cash_on_delivery['status'])
                                            <li>
                                                <form action="{{ route('checkout-complete') }}" method="post"
                                                      class="checkout-payment-form payment-method-form checkout-cash-on-payment">
                                                    @csrf
                                                    <label class="w-100">
                                                        <input type="radio" hidden name="payment_method" checked
                                                               value="cash_on_delivery" data-form=".checkout-cash-on-payment">
                                                        <button type="submit"
                                                                class="payment-method payment-method_parent next-btn-enable d-flex align-items-center overflow-hidden flex-column p-0 w-100 border-selected">
                                                            <div class="d-flex align-items-center gap-3 pt-1">
                                                                <img loading="lazy" decoding="async" width="30" class="dark-support" alt=""
                                                                     src="{{ theme_asset('assets/img/icons/cash-on.png') }}">
                                                                <span
                                                                    class="text-capitalize fs-16">{{ translate('Cash On Delivery') }}</span>
                                                            </div>

                                                            <div class="w-100">
                                                                <div class="collapse show" id="bring_change_amount"
                                                                     data-more="{{ translate('See More') }}"
                                                                     data-less="{{ translate('See Less') }}">
                                                                    <div
                                                                        class="bg-primary-op-05 border border-white rounded text-start p-3 mx-3 my-2">
                                                                        <h6 class="fs-12 fw-semibold mb-1">
                                                                            {{ translate('Change Amount') }}
                                                                            ({{ getCurrencySymbol(type: 'web') }})
                                                                        </h6>
                                                                        <p
                                                                            class="mb-0 fs-12 opacity-75 fw-normal text-transform-none">
                                                                            {{ translate('Insert amount if you need deliveryman to bring') }}
                                                                        </p>
                                                                        <input type="text"
                                                                               class="form-control mt-2 only-integer-input-field"
                                                                               placeholder="{{ translate('Amount') }}"
                                                                               name="bring_change_amount">
                                                                    </div>
                                                                </div>
                                                                <div class="text-center">
                                                                    <a id="bring_change_amount_btn"
                                                                       class="btn primary-color border-0 fs-12 text-center text-capitalize shadow-none border-0 base-color p-0"
                                                                       data-bs-toggle="collapse"
                                                                       href="#bring_change_amount" role="button"
                                                                       aria-expanded="false" aria-controls="change_amount">
                                                                        {{ translate('See Less') }}
                                                                    </a>
                                                                </div>
                                                            </div>
                                                        </button>
                                                    </label>
                                                </form>
                                            </li>
                                        @endif

                                        @if (auth('customer')->check() && $wallet_status == 1)
                                            <li>
                                                <label class="w-100">
                                                    <button
                                                        class="payment-method payment-method_parent d-flex align-items-center gap-3 overflow-hidden w-100 disabled-proceed-to-payment"
                                                        type="submit" data-bs-toggle="modal"
                                                        data-bs-target="#wallet_submit_button">
                                                        <img loading="lazy" decoding="async" width="30"
                                                             src="{{ theme_asset('assets/img/icons/wallet.png') }}"
                                                             class="dark-support" alt="">
                                                        <span class="fs-16">{{ translate('Wallet') }}</span>
                                                    </button>
                                                </label>
                                            </li>
                                        @endif

                                        @if (isset($offline_payment) && $offline_payment['status'] && count($offline_payment_methods) > 0)
                                            <li>
                                                <label class="w-100">
                                                    <span
                                                        class="payment-method payment-method_parent d-flex align-items-center gap-3 overflow-hidden disabled-proceed-to-payment"
                                                        data-bs-toggle="modal"
                                                        data-bs-target="#offline_payment_submit_button">
                                                        <img loading="lazy" decoding="async" width="30"
                                                             src="{{ theme_asset('assets/img/icons/cash-payment.png') }}"
                                                             class="dark-support" alt="">
                                                        <span class="fs-16">{{ translate('Offline Payment') }}</span>
                                                    </span>
                                                </label>
                                            </li>
                                        @endif

                                        @if ($digital_payment['status'] == 1)
                                            @if (count($payment_gateways_list) > 0 ||
                                                    (isset($offline_payment) && $offline_payment['status'] && count($offline_payment_methods) > 0))
                                                <li>
                                                    <label id="digital-payment-btn" class="w-100">
                                                        <span
                                                            class="payment-method payment-method_parent d-flex align-items-center gap-3">
                                                            <img loading="lazy" decoding="async" width="30"
                                                                 src="{{ theme_asset('assets/img/icons/degital-payment.png') }}"
                                                                 class="dark-support" alt="">
                                                            <span class="fs-16">{{ translate('Digital Payment') }}</span>
                                                        </span>
                                                    </label>
                                                </li>

                                                @foreach ($payment_gateways_list as $payment_gateway)
                                                    @php($additionalData = $payment_gateway['additional_data'] != null ? json_decode($payment_gateway['additional_data']) : [])
                                                        <?php
                                                        $gatewayImgPath = dynamicAsset(path: 'public/assets/back-end/img/modal/payment-methods/'.$payment_gateway->key_name.'.png');
                                                        if ($additionalData != null && $additionalData?->gateway_image && file_exists(base_path('storage/app/public/payment_modules/gateway_image/'.$additionalData->gateway_image))) {
                                                            $gatewayImgPath = $additionalData->gateway_image ? dynamicStorage(path: 'storage/app/public/payment_modules/gateway_image/'.$additionalData->gateway_image) : $gatewayImgPath;
                                                        }
                                                        ?>

                                                    <li>
                                                        <form method="post"
                                                              class="digital-payment d--none payment-method-form checkout-payment-{{ $payment_gateway->key_name }}"
                                                              action="{{ route('customer.web-payment-request') }}">
                                                            @csrf
                                                            <input type="text" hidden name="user_id"
                                                                   value="{{ auth('customer')->check() ? auth('customer')->id() : session('guest_id') }}">
                                                            <input type="text" hidden name="customer_id"
                                                                   value="{{ auth('customer')->check() ? auth('customer')->id() : session('guest_id') }}">
                                                            <input type="radio" hidden name="payment_method"
                                                                   value="{{ $payment_gateway->key_name }}"
                                                                   data-form=".checkout-payment-{{ $payment_gateway->key_name }}">
                                                            <input type="text" hidden name="payment_platform"
                                                                   value="web">
                                                            @if ($payment_gateway->mode == 'live' && isset($payment_gateway->live_values['callback_url']))
                                                                <input type="text" hidden name="callback"
                                                                       value="{{ $payment_gateway->live_values['callback_url'] }}">
                                                            @elseif ($payment_gateway->mode == 'test' && isset($payment_gateway->test_values['callback_url']))
                                                                <input type="text" hidden name="callback"
                                                                       value="{{ $payment_gateway->test_values['callback_url'] }}">
                                                            @else
                                                                <input type="text" hidden name="callback"
                                                                       value="">
                                                            @endif
                                                            <input type="text" hidden name="external_redirect_link"
                                                                   value="{{ route('web-payment-success') }}">

                                                            <label class="w-100">
                                                                @php($additional_data = $payment_gateway['additional_data'] != null ? json_decode($payment_gateway['additional_data']) : [])
                                                                <button
                                                                    class="payment-method next-btn-enable d-flex align-items-center gap-3 digital-payment-card overflow-hidden w-100"
                                                                    type="submit">
                                                                    @if (!empty($gatewayImgPath))
                                                                        <img loading="lazy" decoding="async" width="100" class="dark-support"
                                                                             alt=""
                                                                             src="{{ $gatewayImgPath }}">
                                                                        <span class="fs-16">
                                                                            {{ ucwords(str_replace('_', ' ', Str::limit($payment_gateway->key_name ?? '', 80))) }}
                                                                        </span>
                                                                    @else
                                                                        <h4>
                                                                            {{ ucwords(str_replace('_', ' ', $payment_gateway->key_name ?? '')) }}
                                                                        </h4>
                                                                    @endif
                                                                </button>
                                                            </label>
                                                        </form>
                                                    </li>
                                                @endforeach
                                            @endif
                                        @endif
                                    </ul>

                                    @if (auth('customer')->check() && $wallet_status == 1)
                                        <div class="modal fade" id="wallet_submit_button">
                                            <div class="modal-dialog modal-dialog-centered">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title" id="exampleModalLongTitle">
                                                            {{ translate('Wallet payment') }}</h5>
                                                        <button type="reset" class="btn-close" data-bs-dismiss="modal"
                                                                aria-label="Close"></button>
                                                    </div>
                                                    @php($customer_balance = auth('customer')->user()->wallet_balance)
                                                    @php($totalAmount = $amount)
                                                    @php($remain_balance = $customer_balance - $totalAmount)
                                                    <form action="{{ route('checkout-complete-wallet') }}" method="post"
                                                          class="needs-validation checkout-wallet-payment-form">
                                                        @csrf
                                                        <div class="modal-body">
                                                            <div class="form-row mb-3">
                                                                <div class="form-group col-12">
                                                                    <label
                                                                        for="">{{ translate('Your current balance') }}</label>
                                                                    <input class="form-control" type="text"
                                                                           value="{{ webCurrencyConverter($customer_balance) }}"
                                                                           readonly>
                                                                </div>
                                                            </div>

                                                            <div class="form-row mb-3">
                                                                <div class="form-group col-12">
                                                                    <label
                                                                        for="">{{ translate('Order Amount') }}</label>
                                                                    <input class="form-control" type="text"
                                                                           value="{{ webCurrencyConverter($totalAmount) }}"
                                                                           readonly>
                                                                </div>
                                                            </div>
                                                            <div class="form-row mb-2">
                                                                <div class="form-group col-12">
                                                                    <label for="">
                                                                        {{ $isWalletBalanceSufficient ? translate('Remaining balance') : translate('Insufficient balance') }}
                                                                    </label>
                                                                    <input class="form-control {{ $isWalletBalanceSufficient ? '' : 'text-danger' }}" type="text"
                                                                           value="{{ webCurrencyConverter($isWalletBalanceSufficient ? $remain_balance : $walletShortfall) }}"
                                                                           readonly>
                                                                    @if (! $isWalletBalanceSufficient)
                                                                        <label
                                                                            class="text-danger mt-2">{{ translate('You do not have sufficient balance to pay for this order') }}
                                                                            !!</label>
                                                                    @endif
                                                                </div>
                                                            </div>

                                                        </div>
                                                        <div class="modal-footer">
                                                            <button type="button" data-bs-dismiss="modal"
                                                                    class="update_cart_button fs-16 btn btn-secondary"
                                                                    data-dismiss="modal">{{ translate('Close') }}</button>
                                                            <button type="submit"
                                                                    class="update_cart_button update_wallet_cart_button fs-16 btn btn-primary"
                                                                {{ $isWalletBalanceSufficient ? '' : 'disabled' }}>{{ translate('Submit') }}</button>
                                                        </div>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>
                                    @endif

                                    @if (isset($offline_payment) && $offline_payment['status'])
                                        <div class="modal fade" id="offline_payment_submit_button">
                                            <div class="modal-dialog modal-dialog-centered modal-lg" role="document">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <h5 class="modal-title" id="exampleModalLongTitle">
                                                            {{ translate('Offline Payment') }}</h5>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal"
                                                                aria-label="Close"></button>
                                                    </div>
                                                    <form action="{{ route('offline-payment-checkout-complete') }}"
                                                          method="post" class="needs-validation form-loading-button-form">
                                                        @csrf
                                                        <div class="modal-body p-2 p-md-3">

                                                            <div class="text-center px-5">
                                                                <img loading="lazy" decoding="async" src="{{ theme_asset('assets/img/offline-payments.png') }}"
                                                                     alt="">
                                                                <p class="py-2">
                                                                    {{ translate('Pay with any method below and fill in the required information.') }}
                                                                </p>
                                                            </div>

                                                            <div class="">

                                                                <select class="form-select" id="pay-offline-method"
                                                                        name="payment_by" required>
                                                                    <option value="">
                                                                        {{ translate('Select Payment Method') }}</option>
                                                                    @foreach ($offline_payment_methods as $method)
                                                                        <option value="{{ $method->id }}">
                                                                            {{ translate('Payment Method') . ' : ' . $method->method_name }}
                                                                        </option>
                                                                    @endforeach
                                                                </select>
                                                            </div>

                                                            <div class="" id="method-filed-div">
                                                                <div class="text-center py-5">
                                                                    <img loading="lazy" decoding="async" class="pt-5"
                                                                         src="{{ theme_asset('assets/img/offline-payments-vectors.png') }}"
                                                                         alt="">
                                                                    <p class="py-2 pb-5 text-muted">
                                                                        {{ translate('Select a payment method first') }}
                                                                    </p>
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div class="modal-footer">
                                                            <button type="button" data-bs-dismiss="modal"
                                                                    class="fs-16 btn btn-secondary">{{ translate('Close') }}</button>
                                                            <button type="submit"
                                                                    class="fs-16 btn btn-primary">{{ translate('Submit') }}</button>
                                                        </div>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>
                                    @endif
                                </div>
                            @endif

                        </div>
                    </div>
                </div>
                @include('theme-views.partials._order-summery')
            </div>
        </div>
    </main>
    <span class="get-payment-method-list" data-action="{{ route('pay-offline-method-list') }}"></span>
@endsection

@push('script')
    <script src="{{ theme_asset('assets/js/payment-page.js') }}" defer></script>
@endpush

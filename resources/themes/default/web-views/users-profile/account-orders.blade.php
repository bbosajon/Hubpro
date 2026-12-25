@extends('layouts.front-end.profile')

@section('title', translate('My Order List'))
@push('css_or_js')
    <link rel="stylesheet" href="{{ theme_asset(path: 'public/assets/front-end/css/payment.css') }}">
@endpush
@section('content')

    <div class="container py-2 py-md-4 p-0 p-md-2 user-profile-container px-5px">
        <div class="row">
            @include('web-views.partials._profile-aside')

            <section class="col-lg-9 __customer-profile customer-profile-wishlist px-0 d-flex flex-column">
                <div class="card __card d-flex web-direction customer-profile-orders flex-grow-1">
                    <div class="card-body d-flex flex-column">
                        <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap mb-3">
                            <div class="d-flex align-items-center justify-content-between gap-2">
                                <h5 class="font-bold m-0 fs-16">
                                    {{ translate('My Order') }}
                                    @if($orders->total() > 0)
                                        <span>({{ $orders->total() }})</span>
                                    @endif
                                </h5>
                            </div>
                            <div class="d-flex align-items-center gap-2">
                                <button class="profile-aside-btn btn btn--primary px-2 rounded px-2 py-1 d-lg-none">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 15 15" fill="none">
                                        <path fill-rule="evenodd" clip-rule="evenodd"
                                                d="M7 9.81219C7 9.41419 6.842 9.03269 6.5605 8.75169C6.2795 8.47019 5.898 8.31219 5.5 8.31219C4.507 8.31219 2.993 8.31219 2 8.31219C1.602 8.31219 1.2205 8.47019 0.939499 8.75169C0.657999 9.03269 0.5 9.41419 0.5 9.81219V13.3122C0.5 13.7102 0.657999 14.0917 0.939499 14.3727C1.2205 14.6542 1.602 14.8122 2 14.8122H5.5C5.898 14.8122 6.2795 14.6542 6.5605 14.3727C6.842 14.0917 7 13.7102 7 13.3122V9.81219ZM14.5 9.81219C14.5 9.41419 14.342 9.03269 14.0605 8.75169C13.7795 8.47019 13.398 8.31219 13 8.31219C12.007 8.31219 10.493 8.31219 9.5 8.31219C9.102 8.31219 8.7205 8.47019 8.4395 8.75169C8.158 9.03269 8 9.41419 8 9.81219V13.3122C8 13.7102 8.158 14.0917 8.4395 14.3727C8.7205 14.6542 9.102 14.8122 9.5 14.8122H13C13.398 14.8122 13.7795 14.6542 14.0605 14.3727C14.342 14.0917 14.5 13.7102 14.5 13.3122V9.81219ZM12.3105 7.20869L14.3965 5.12269C14.982 4.53719 14.982 3.58719 14.3965 3.00169L12.3105 0.915687C11.725 0.330188 10.775 0.330188 10.1895 0.915687L8.1035 3.00169C7.518 3.58719 7.518 4.53719 8.1035 5.12269L10.1895 7.20869C10.775 7.79419 11.725 7.79419 12.3105 7.20869ZM7 2.31219C7 1.91419 6.842 1.53269 6.5605 1.25169C6.2795 0.970186 5.898 0.812187 5.5 0.812187C4.507 0.812187 2.993 0.812187 2 0.812187C1.602 0.812187 1.2205 0.970186 0.939499 1.25169C0.657999 1.53269 0.5 1.91419 0.5 2.31219V5.81219C0.5 6.21019 0.657999 6.59169 0.939499 6.87269C1.2205 7.15419 1.602 7.31219 2 7.31219H5.5C5.898 7.31219 6.2795 7.15419 6.5605 6.87269C6.842 6.59169 7 6.21019 7 5.81219V2.31219Z"
                                                fill="white"/>
                                    </svg>
                                </button>
                            </div>
                        </div>

                        <div class="d-flex align-items-start justify-content-between gap-2 flex-wrap">
                            <div>
                                @include('web-views.partials._profile-module-tabs')
                            </div>
                            <div class="d-flex align-items-center gap-2 border rounded py-1 px-3 mb-3">
                                <i class="fi fi-rr-bars-filter"></i>
                                <select name="filter" id="orderFilter"
                                        class="bg-transparent outline-0 fs-14 w-auto border-0 p-0">
                                    @foreach($statusFilterOptions as $statusFilterOption)
                                        <option value="{{ $statusFilterOption['url'] }}" {{ $statusFilterOption['is_selected'] ? 'selected' : '' }}>
                                            {{ $statusFilterOption['label'] }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        @if($orders->count()>0)
                            <div class="row g-3">
                                @foreach($orders as $order)
                                    <div class="col-md-6">
                                        <div class="cus-shadow rounded-8 p-xl-3 p-2">
                                            <div class="media-order">
                                                <a href="{{ route($orderRoutes['details'], ['id' => $order->id]) }}"
                                                   class="d-block position-relative w-70px border rounded h-70px min-w-60px">
                                                    @if($order->seller_is == 'seller')
                                                        <img loading="lazy" decoding="async" alt="{{ translate('Shop') }}"
                                                             src="{{ getStorageImages(path: $web_config['business_mode'] === 'single' ? null : $order?->seller?->shop->image_full_url, type: 'shop') }}"
                                                             class="w-100 h-100">
                                                    @elseif($order->seller_is == 'admin')
                                                        <img loading="lazy" decoding="async" alt="{{ translate('Shop') }}"
                                                             src="{{ getStorageImages(path: getInHouseShopConfig(key: 'image_full_url'), type: 'shop') }}"
                                                             class="w-100 h-100">
                                                    @endif
                                                </a>
                                                <div class="cont w-auto text-start flex-grow-1">
                                                    <div
                                                        class="d-flex align-items-center justify-content-between gap-2">
                                                        <div class="d-flex align-items-center gap-1 flex-wrap">
                                                            <h6 class="mb-0">
                                                                <a href="{{ route($orderRoutes['details'], ['id' => $order->id]) }}"
                                                                   class="fs-14 font-semibold min-w-110 line--limit-1">
                                                                    {{ translate('Order') }} #{{$order['id']}}
                                                                </a>
                                                            </h6>
                                                            <div>
                                                                @if($order->edited_status == 1)
                                                                    <span class="edit-text title-semidark fs-14">
                                                                    {{ (translate('Edited')) }}
                                                                        @if($order?->latestEditHistory?->order_due_payment_status == 'unpaid' && $order?->latestEditHistory?->order_due_payment_method != "offline_payment" && $order?->latestEditHistory?->order_due_payment_method != "cash_on_delivery" && $order?->latestEditHistory?->order_due_amount > 0)
                                                                            <span data-toggle="tooltip"
                                                                                  data-title="{{ translate('You will pay the due amount')}}">
                                                                         <i class="fi fi-sr-usd-circle text-danger"></i>
                                                                        </span>
                                                                        @endif

                                                                        @if($order?->latestEditHistory?->order_return_payment_status == 'pending' && $order?->latestEditHistory?->order_return_amount > 0)
                                                                            <span data-toggle="tooltip"
                                                                                  data-title="{{ translate('Admin returns the excess amount to you')}}">
                                                                            <i class="fi fi-sr-usd-circle text-danger"></i>
                                                                        </span>
                                                                        @endif
                                                                </span>
                                                                @endif

                                                                @if($order['order_status']=='failed' || $order['order_status']=='canceled')
                                                                    <span
                                                                        class="status-badge rounded-pill __badge badge-soft-danger fs-12 font-semibold text-capitalize">
                                                                    {{ translate($order['order_status'] =='failed' ? 'failed_to_deliver' : $order['order_status']) }}
                                                                </span>
                                                                @elseif($order['order_status']=='confirmed' || $order['order_status']=='processing' || $order['order_status']=='delivered')
                                                                    <span
                                                                        class="status-badge rounded-pill __badge badge-soft-success fs-12 font-semibold text-capitalize">
                                                                    {{ translate($order['order_status']=='processing' ? 'packaging' : $order['order_status']) }}
                                                                </span>
                                                                @else
                                                                    <span
                                                                        class="status-badge rounded-pill __badge badge-soft-primary fs-12 font-semibold text-capitalize">
                                                                    {{ translate($order['order_status']) }}
                                                                </span>
                                                                @endif
                                                            </div>
                                                        </div>
                                                        <div class="btn-group myorder-dropdown">
                                                            <button class="btn p-0 bg-transparent m-0 outline-0"
                                                                    type="button" data-toggle="dropdown"
                                                                    aria-expanded="false">
                                                                <i class="fi fi-rr-menu-dots-vertical fs-14"></i>
                                                            </button>
                                                            <ul class="dropdown-menu dropdown-menu-right p-2">
                                                                <li>
                                                                    <div class="dropdown-item w-100">
                                                                        <a class="d-flex align-items-center justify-content-between w-100 fs-14 gap-2"
                                                                           href="{{route($orderRoutes['invoice'], [$order->id]) }}"
                                                                           title="{{ translate('Download invoice') }}">
                                                                            {{ translate('Download Invoice') }} <i
                                                                                class="fi fi-rr-download web-text-primary"></i>
                                                                        </a>
                                                                    </div>
                                                                </li>
                                                                <li>
                                                                    <div class="dropdown-item w-100">
                                                                        <a class="d-flex align-items-center justify-content-between w-100 fs-14 gap-2"
                                                                           href="{{ route($orderRoutes['details'], ['id' => $order->id]) }}"
                                                                           title="{{ translate('View order details') }}">
                                                                            {{ translate('View Order Details') }} <i
                                                                                class="fa fa-eye web-text-primary"></i>
                                                                        </a>
                                                                    </div>
                                                                </li>
                                                                @if($order->edited_status == 1 && $order?->latestEditHistory?->order_due_payment_status == 'unpaid' && $order?->latestEditHistory?->order_due_payment_method != "offline_payment" && $order?->latestEditHistory?->order_due_payment_method != "cash_on_delivery" && $order?->latestEditHistory?->order_due_amount > 0)
                                                                    <li>
                                                                        <button
                                                                            class="dropdown-item d-flex align-items-center justify-content-between fs-14 gap-2"
                                                                            type="button"
                                                                            title="{{ translate('View order details') }}"
                                                                            data-toggle="modal"
                                                                            data-target="#choosePaymentMethodModal-shared"
                                                                            data-order-id="{{ $order->id }}"
                                                                            data-due-amount="{{ $paymentModalOrders[$order->id]['due_amount'] ?? '' }}"
                                                                            data-due-label="{{ $paymentModalOrders[$order->id]['due_label'] ?? '' }}"
                                                                            data-remaining-label="{{ $paymentModalOrders[$order->id]['remaining_label'] ?? '' }}"
                                                                            data-wallet-insufficient="{{ ($paymentModalOrders[$order->id]['is_wallet_insufficient'] ?? false) ? 1 : 0 }}"
                                                                            data-physical="{{ ($paymentModalOrders[$order->id]['is_physical'] ?? false) ? 1 : 0 }}">
                                                                            {{ translate('Pay Due') }}
                                                                            <i class="bi bi-eye-fill"></i>
                                                                        </button>
                                                                    </li>
                                                                @endif
                                                            </ul>
                                                        </div>
                                                    </div>
                                                    <span class="fs-12 font-weight-medium">
                                                        <span class="text-dark fw-semibold">
                                                            {{ $order->order_details_sum_qty }}
                                                        </span>
                                                        {{ translate('Products') }}
                                                    </span>
                                                    <div
                                                        class="d-flex align-items-center justify-content-between gap-1 flex-wrap mt-1">
                                                        <div class="text-secondary-50 fs-12 font-weight-normal">
                                                            {{date('d M, Y h:i A',strtotime($order['created_at'])) }}
                                                        </div>
                                                        <div class="web-text-primary fs-16 font-bold">
                                                            {{ $orderTotalAmounts[$order->id] }}
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        @else
                            <div class="d-flex justify-content-center align-items-center flex-grow-1">
                                <div class="d-flex flex-column justify-content-center align-items-center gap-3">
                                    <img loading="lazy" decoding="async"
                                        src="{{ theme_asset(path: 'public/assets/front-end/img/empty-icons/empty-orders.svg') }}"
                                        alt="" width="100">
                                    <h5 class="text-muted fs-14 font-semi-bold text-center">{{ translate('You do not have any order yet') }}
                                        !</h5>
                                </div>
                            </div>
                        @endif
                        <div class="card-footer border-0">
                            {{$orders->links() }}
                        </div>
                    </div>
                </div>

            </section>
        </div>

    </div>
    @if($orderSuccessIds && auth('customer')->check())
        <div class="modal fade" id="order_successfully" aria-labelledby="order_successfully" tabindex="-1"
             aria-hidden="true">
            <div class="modal-dialog modal--md modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-body rtl">
                        <div class="d-flex justify-content-end pb-2">
                            <button class="close close-quick-view-modal ps-2 pe-1 z-index-99" type="button"
                                    data-dismiss="modal" aria-label="Close">
                                <span aria-hidden="true">&times;</span>
                            </button>
                        </div>
                        <div class="text-center px-sm-3 pb-2 pt-4 mt-xl-1">
                            <div class="mb-20">
                                <img loading="lazy" decoding="async" width="56" height="56" class=""
                                     src="{{theme_asset(path: "public/assets/front-end/img/icons/checked-circle.png")}}"
                                     alt="">
                            </div>
                            <h6 class="mb-3 fs-18 fw-semibold">{{translate('Thank You For Your Purchase!')}}</h6>
                            <p class="fs-14 title-semidark mb-30">
                                {{ translate('We have received your order and will ship it shortly.') }}
                                {{ count($orderSuccessIds) > 1 ? translate('Your Order IDs') : translate('Your Order ID') }}
                                {{ implode(', ', $orderSuccessIds) }}
                                {{ translate('Keep it handy for tracking.') }}
                            </p>
                            <a href="{{ $exploreUrl }}"
                               class="btn btn--primary font-bold px-4 font-weight-normal rounded-10">
                                {{ translate('Explore More Items') }}
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if(!empty($paymentModalOrders))
        @include('web-views.partials._choose-payment-method-order-details',[
            'order' => null,
            'sharedPaymentModal' => true,
            'isPhysicalProduct' => false,
            'paymentGatewayList' => $paymentGatewayList,
         ])
    @endif

@endsection

@push('script')
    <script src="{{ theme_asset(path: 'public/assets/front-end/js/payment.js') }}" defer></script>
    @if(!empty($paymentModalOrders))
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                const modal = document.getElementById('choosePaymentMethodModal-shared');
                const codForm = modal.querySelector('#cash_on_delivery_form');
                const pristineMethodInput = codForm.querySelector('input[type="hidden"][name="payment_method"]');

                $(modal).on('show.bs.modal', function (event) {
                    const trigger = event.relatedTarget;

                    if (!trigger || !trigger.dataset.orderId) {
                        return;
                    }

                    const orderId = trigger.dataset.orderId;
                    const isPhysical = trigger.dataset.physical === '1';
                    const isWalletInsufficient = trigger.dataset.walletInsufficient === '1';

                    modal.querySelectorAll('input[name="order_id"]').forEach(function (input) {
                        input.value = orderId;
                    });
                    modal.querySelectorAll('.payment-modal-due-label').forEach(function (label) {
                        label.textContent = trigger.dataset.dueLabel;
                    });
                    modal.querySelectorAll('.payment-modal-remaining-label').forEach(function (label) {
                        label.textContent = trigger.dataset.remainingLabel;
                    });
                    modal.querySelectorAll('.offline_payment_method_button').forEach(function (button) {
                        button.dataset.orderId = orderId;
                        button.dataset.editDueAmount = trigger.dataset.dueAmount;
                    });
                    modal.querySelectorAll('.pay_offline_method').forEach(function (select) {
                        select.dataset.orderId = orderId;
                        select.dataset.editDue = trigger.dataset.dueAmount;
                        select.value = '';
                    });
                    modal.querySelectorAll('.payment-method-content-loader').forEach(function (field) {
                        field.id = 'payment_method_field_' + orderId;
                        field.innerHTML = '';
                    });

                    modal.querySelectorAll('input[type="radio"]').forEach(function (radio) {
                        radio.checked = false;
                    });
                    modal.querySelectorAll('.payment-method-active, .border-selected').forEach(function (card) {
                        card.classList.remove('payment-method-active', 'border-selected');
                    });
                    codForm.querySelectorAll('input[type="hidden"][name="payment_method"]').forEach(function (input) {
                        if (input !== pristineMethodInput) {
                            input.remove();
                        }
                    });
                    pristineMethodInput.value = 'cash_on_delivery';
                    if (!pristineMethodInput.isConnected) {
                        codForm.prepend(pristineMethodInput);
                    }
                    modal.querySelectorAll('.cash-on-delivery-section').forEach(function (section) {
                        section.classList.remove('d-none');
                    });
                    modal.querySelectorAll('.offline-payment-section, .pay_offline_card').forEach(function (section) {
                        section.classList.add('d-none');
                    });
                    modal.querySelectorAll('.payment-modal-cod-option').forEach(function (option) {
                        option.classList.toggle('d-none', !isPhysical);
                        const codCard = option.querySelector('.cod-for-cart');
                        if (codCard && isPhysical) {
                            codCard.classList.add('payment-method-active');
                        }
                    });

                    modal.querySelectorAll('.pay-via-wallet').forEach(function (walletCard) {
                        $(walletCard).tooltip('dispose');
                        walletCard.classList.toggle('wallet-disabled', isWalletInsufficient);
                        if (isWalletInsufficient) {
                            walletCard.setAttribute('title', walletCard.dataset.insufficientTitle);
                            $(walletCard).tooltip();
                        } else {
                            walletCard.removeAttribute('title');
                        }
                    });
                    modal.querySelectorAll('.wallet-info-section').forEach(function (info) {
                        info.classList.add('d-none');
                        info.classList.remove('is-active');
                    });
                });
            });
        </script>
    @endif
    @if($orderSuccessIds)
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                const modalEl = document.getElementById('order_successfully');
                const orderModal = new bootstrap.Modal(modalEl, {
                    backdrop: 'static',
                    keyboard: false
                });
                orderModal.show();
                document.getElementById('modal-close-btn').addEventListener('click', function () {
                    setTimeout(() => {
                        orderModal.hide();
                    }, 600);
                });
            });
        </script>
    @endif
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const filterSelect = document.getElementById('orderFilter');
            filterSelect.addEventListener('change', function () {
                const url = this.value;
                if (url) {
                    window.location.href = url;
                }
            });
        });
    </script>
@endpush

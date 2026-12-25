@extends('layouts.front-end.profile')

@section('title', translate('Track Order'))

@push('css_or_js')
    <meta property="og:image" content="{{$web_config['web_logo']['path']}}"/>
    <meta property="og:title" content="{{$web_config['company_name']}} "/>
    <meta property="og:url" content="{{config('app.url')}}">
    <meta property="og:description" content="{{ $web_config['meta_description'] }}">
    <meta property="twitter:card" content="{{$web_config['web_logo']['path']}}"/>
    <meta property="twitter:title" content="{{$web_config['company_name']}}"/>
    <meta property="twitter:url" content="{{config('app.url')}}">
    <meta property="twitter:description" content="{{ $web_config['meta_description'] }}">

    <link rel="stylesheet" media="screen"
          href="{{theme_asset(path: 'public/assets/front-end/vendor/nouislider/distribute/nouislider.min.css')}}"/>
    <link rel="stylesheet"
          href="{{ theme_asset(path: 'public/assets/front-end/plugin/intl-tel-input/css/intlTelInput.css') }}">

    <link rel="stylesheet" href="{{ theme_asset(path: 'public/assets/front-end/css/payment.css') }}">
@endpush

@section('content')

    <div class="modal fade rtl z-1049 order-choose-payment-method-modal" id="order-details">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content" id="order-view-details-modal">
                <div class="modal-header border-0 px-2 pt-2 pb-0 align-items-start">
                     <div class="d-flex w-100 flex-wrap align-items-center justify-content-between gap-md-3 gap-2 mx-3 mb-2 modal-header-section">
                        <div class="flex-grow-1">
                            <div class="d-flex flex-column gap-1 mb-2">
                                <h6 class="modal-title d-flex gap-2 align-items-center mb-0" id="reviewModalLabel">
                                    <span class="fs-18 fw-bold">{{translate('Order')}} #{{ $orderDetails['id'] }}</span>
                                    @if($orderDetails['edited_status'] == 1)
                                        <span class="fw-normal fs-12">({{ translate('Edited') }})</span>
                                    @endif
                                </h6>

                                @if ($order_verification_status && $orderDetails->order_type == "default_type")
                                    <h5 class="fs-12 mb-0">{{translate('Verification code')}}
                                        : {{ $orderDetails['verification_code'] }}</h5>
                                @endif
                                <p class="fs-12 mb-0">{{date('D, d M, Y ',strtotime($orderDetails['created_at']))}}</p>
                            </div>
                        </div>
                        <div class="d-flex flex-column gap-2">
                            <div class="d-flex gap-2 align-items-center">
                                <p class="text-capitalize m-0 fs-14 opacity-70">{{ translate('Order Status') }} :</p>
                                <span
                                    class="fs-12 px-2 py-1 lh-1 rounded bg-primary bg-opacity-10 text-primary border border-base">
                                {{ translate($orderDetails['order_status']) }}
                            </span>
                            </div>
                            <div class="d-flex gap-2 align-items-center">
                                <p class="text-capitalize m-0 fs-14 opacity-70">{{ translate('Payment Status') }} :</p>
                                @if($orderDetails['payment_status']=="paid")
                                    <span class="fs-12 text-success">{{ translate('Paid') }}</span>
                                @else
                                    <span class="fs-12 text-danger">{{ translate('Unpaid') }}</span>
                                @endif
                            </div>
                        </div>
                    </div>
                    <div class="d-flex justify-content-end flex-grow-1">
                        <button type="button" class="btn bg-light text-muted fs-12 btn-circle p-0 lh-1 flex-shrink-0"
                                style="--size: 32px;" data-dismiss="modal" aria-label="Close">
                            <i class="fi fi-sr-cross d-flex"></i>
                        </button>
                    </div>
                </div>

                <div class="modal-body px-sm-4 pt-0" id="order-details-section">
                    <div class="row g-3 mb-2">
                        @if(($orderDetails['payment_method'] == 'cash_on_delivery' || $orderDetails?->latestEditHistory?->order_due_payment_method == 'cash_on_delivery') && $orderDetails['bring_change_amount'] > 0)
                        <div class="col-md-12">
                            <div class="__badge soft-primary py-2 fs-14 text-dark rounded">
                                {{ translate('Please bring') }}
                                <strong> {{ $orderDetails['bring_change_amount'] }} {{ $orderDetails['bring_change_amount_currency'] ?? '' }}</strong> {{ translate('In change when making the delivery') }}
                            </div>
                        </div>
                        @endif
                        <div class="{{ $showOnlyPaymentInfo ? 'col-md-6' : 'col-md-12' }}">
                            <div class="h-100 bg-light rounded-10 p-3 p-sm-4">
                                <div class="d-flex flex-column gap-2 h-100">
                                    <h6 class="fs-14 text-capitalize fw-semibold">{{ translate('Payment Information') }}</h6>
                                    <div class="d-flex flex-column gap-2 bg-white rounded py-3 px-3 h-100">
                                        <div class="fs-12 d-flex gap-2">
                                            <span class="text-muted">{{ translate('Payment Status') }} :</span>
                                            @if($orderDetails->edited_status == 1 && $orderDetails->edit_due_amount > 0 && $orderDetails?->latestEditHistory?->order_due_payment_method != "cash_on_delivery" && $orderDetails?->latestEditHistory?->order_due_payment_status == "unpaid")
                                                <span
                                                    class="text-success fw-semibold">{{ translate('Partially Paid') }}</span>
                                            @else
                                                <span
                                                    class="text-success fw-semibold">{{ translate($orderDetails['payment_status']) }}</span>
                                            @endif
                                        </div>
                                        <div class="fs-12 d-flex gap-2">
                                            <span class="text-muted">{{ translate('Amount') }} :</span>
                                            <span
                                                class="text-dark fw-semibold">{{ webCurrencyConverter(amount: $orderDetails['init_order_amount']) }}</span>
                                        </div>
                                        <div class="fs-12 d-flex gap-2">
                                            <span class="text-muted">{{ translate('Payment Method') }} :</span>
                                            <span
                                                class="text-dark fw-semibold">{{ translate($orderDetails['payment_method']) }}</span>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        @if($orderDetails->edited_status == 1 && ($orderDetails?->latestEditHistory?->order_due_payment_method == "offline_payment" || $orderDetails?->latestEditHistory?->order_due_payment_method == "cash_on_delivery" || $orderDetails?->latestEditHistory?->order_due_payment_status == "paid"))
                            <div class="col-lg-6">
                                <div class="h-100 bg-light rounded-10 p-3 p-sm-4">
                                    <div class="d-flex flex-column gap-2 h-100">
                                        <h6 class="fs-14 text-capitalize fw-semibold">{{ translate('Another Payment Info') }}</h6>
                                        <div class="d-flex flex-column gap-2 bg-white rounded py-3 px-3 fs-12">
                                            <div class="d-flex gap-2">
                                                <span class="text-muted">{{ translate('Payment Status') }} :</span>
                                                <span
                                                    class="text-success fw-semibold">{{translate($orderDetails?->latestEditHistory?->order_due_payment_status) }}</span>
                                            </div>
                                            <div class="d-flex gap-2">
                                                <span class="text-muted">{{ translate('Due amount') }} :</span>
                                                <span class="text-dark fw-semibold"> {{ webCurrencyConverter($orderDetails?->latestEditHistory?->order_due_amount) }}</span>
                                            </div>
                                            <div class="d-flex gap-2">
                                                <span class="text-muted">{{ translate('Payment Method') }} :</span>
                                                <span class="text-dark fw-semibold">{{translate( $orderDetails?->latestEditHistory?->order_due_payment_method) }} ({{ webCurrencyConverter($orderDetails?->latestEditHistory?->order_due_amount) }})</span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        @elseif($orderDetails->edited_status == 1 && $orderDetails?->latestEditHistory?->order_due_payment_status == 'unpaid' && $orderDetails?->latestEditHistory?->order_due_payment_method != "offline_payment" && $orderDetails?->latestEditHistory?->order_due_payment_method != "cash_on_delivery" && $orderDetails?->latestEditHistory?->order_due_amount > 0)
                            <div class="col-lg-6">
                                <div class="h-100 light-box rounded-10 p-3 p-sm-4">
                                    <div
                                        class="d-flex flex-column justify-content-between align-items-center gap-2 text-center">
                                        <h4 class="fs-16 text-danger mb-0">{{ translate('Pay Due Bill') }}</h4>
                                        <h4 class="fs-16 text-dark fw-bold mb-0">{{ webCurrencyConverter(amount: $orderDetails['edit_due_amount']) }}</h4>
                                        <p class="fs-12 mb-0">
                                            {{ translate('The order total increased. Pay the amount to continue processing.') }}
                                        </p>
                                        <button type="button"
                                                class="btn btn--primary lh-1 pay-now-btn">{{ translate('Pay Now') }}</button>
                                    </div>
                                </div>
                            </div>
                        @elseif($orderDetails->edited_status == 1 && $orderDetails?->latestEditHistory?->order_return_payment_status === 'pending')
                            <div class="col-lg-6">
                                <div class="h-100 bg-light rounded-10 p-3 p-sm-4 text-center">
                                    <h4 class="fs-16 text-danger mb-0">{{ translate('Amount to Be Returned') }}</h4>
                                    <h4 class="fs-16 text-dark fw-bold mb-0">{{ webCurrencyConverter($orderDetails['edit_return_amount']) }}</h4>
                                    <p class="fs-12 mb-0">{{ translate('You will receive this amount. Wait for admin to process the return.') }}</p>
                                </div>
                            </div>
                        @elseif($orderDetails->edited_status == 1 && $orderDetails?->latestEditHistory?->order_return_payment_status == "returned")
                            <div class="col-lg-6">
                                <div class="h-100 bg-light rounded-10 p-3 p-sm-4 text-center">
                                    <h6 class="fs-14 d-flex w-100 justify-content-between gap-2 mb-2">
                                        <span
                                            class="text-capitalize text-dark fw-semibold">{{translate('Return Payment info')}}</span>
                                        <span
                                            class="fs-12 fw-semibold text-{{$orderDetails['payment_status'] == 'paid' ? 'success' : 'danger'}} text-capitalize">{{$orderDetails['payment_status']}}</span>
                                    </h6>
                                    <div class="fs-12 d-flex justify-content-start gap-2">
                                        <span class="text-muted text-capitalize">{{translate('Return Payment method')}} :</span>
                                        <span
                                            class="text-dark text-capitalize fw-semibold">{{ $orderDetails?->latestEditHistory?->order_return_payment_method }}</span>
                                    </div>
                                    <div class="fs-12 d-flex justify-content-start gap-2">
                                        <span class="text-muted text-capitalize">{{translate('Return Amount')}} :</span>
                                        <span
                                            class="text-dark text-capitalize fw-semibold">{{ webCurrencyConverter(amount: $orderDetails?->latestEditHistory?->order_return_amount) }}</span>
                                    </div>
                                    <div class="bg-white py-2 px-2 rounded text-start fs-14">
                                        #{{ translate('Note') }}
                                        :{{ $orderDetails?->latestEditHistory?->order_return_payment_note }}
                                    </div>
                                </div>
                            </div>
                        @endif
                    </div>

                    <div class="product-table-wrap">
                        <div class="table-responsive">
                            <table
                                class="table __table text-capitalize text-start table-align-middle min-w400 text-dark fs-12 text-nowrap">
                                <thead class="light-box mb-3">
                                <tr>
                                    <th>{{ translate('Serial') }}</th>
                                    <th class="min-w-300">{{ translate('Item List') }}</th>
                                    <th class="text-center">{{ translate('Quantity') }}</th>
                                    <th class="text-end">{{ translate('Price') }}</th>
                                    <th class="text-end">{{ translate('Discount') }}</th>
                                    <th class="text-end">{{ translate('Total') }}</th>
                                </tr>
                                </thead>
                                <tbody>
                                @foreach($orderItemRows as $itemRow)
                                    <tr>
                                        <td>{{ $itemRow['number'] }}</td>
                                        <td>
                                            <div class="media align-items-center gap-3">
                                                <img loading="lazy" decoding="async"
                                                    src="{{ getStorageImages(path: $itemRow['item']?->product?->thumbnail_full_url, type: 'product') }}"
                                                    class="rounded border w-50px aspect-1"
                                                    alt="{{ translate('Product') }}">
                                                <div>
                                                    <h6 class="title-color mb-2 fs-12 fw-semibold">{{ Str::limit($itemRow['product_name'],50) }}</h6>
                                                    <small>{{ translate('Unit Price') }}
                                                        : {{ webCurrencyConverter($itemRow['item']['price']) }}</small><br>
                                                    @if($itemRow['item']->variant)
                                                        <small>{{ translate('Variation') }}
                                                            : {{ $itemRow['item']['variant'] }}</small>
                                                    @endif
                                                </div>
                                            </div>
                                        </td>
                                        <td class="text-center">{{ $itemRow['item']->qty }}</td>
                                        <td class="text-end">{{ webCurrencyConverter($itemRow['line_price']) }}</td>
                                        <td class="text-end">{{ webCurrencyConverter($itemRow['item']['discount']) }}</td>
                                        <td class="text-end">{{ webCurrencyConverter($itemRow['line_total']) }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div class="light-box rounded-10 p-1">
                        <div class="table-responsive">
                            <table class="table table-borderless table-align-middle text-capitalize">
                                <thead>
                                <tr class="fs-14">
                                    <th>{{translate('Item price')}}</th>
                                    @if ($orderDetails['order_type'] == 'default_type' && $orderDetails['is_shipping_free'] != 1)
                                        <th>{{translate('Shipping')}}</th>
                                    @endif
                                    @if($orderDetails['tax_model'] == 'exclude')
                                        <th>{{translate('Tax')}}</th>
                                    @endif
                                    <th>{{translate('Discount')}}</th>
                                    <th>{{translate('Coupon Discount')}}</th>
                                    @if ($orderTotals['shows_referral_discount'])
                                        <th>{{translate('Referral Discount')}}</th>
                                    @endif
                                    @if ($orderTotals['shows_extra_discount'])
                                        <th>{{translate('Extra discount')}}</th>
                                    @endif
                                    <th>{{translate('Total')}} @if ($orderDetails->tax_model =='include')
                                            <small>({{translate('Tax incl.')}})</small>
                                        @endif
                                    </th>
                                </tr>
                                </thead>
                                <tbody>
                                <tr class="fs-14 fw-bold">
                                    <td>{{ webCurrencyConverter($orderTotals['sub_total']) }}</td>
                                    @if ($orderDetails['order_type'] == 'default_type' && $orderDetails['is_shipping_free'] != 1)
                                        <td>{{ webCurrencyConverter($orderTotals['shipping_cost']) }}</td>
                                    @endif
                                    @if($orderDetails['tax_model'] == 'exclude')
                                        <td>{{ webCurrencyConverter($orderDetails['total_tax_amount']) }}</td>
                                    @endif
                                    <td>-{{ webCurrencyConverter($orderTotals['discount_on_product']) }}</td>
                                    <td>-{{ webCurrencyConverter($orderTotals['coupon_discount']) }}</td>
                                    @if ($orderTotals['shows_referral_discount'])
                                        <td>-{{ webCurrencyConverter($orderTotals['refer_and_earn_discount']) }}</td>
                                    @endif
                                    @if ($orderTotals['shows_extra_discount'])
                                        <td>-{{ webCurrencyConverter($orderTotals['extra_discount']) }}</td>
                                    @endif
                                    <td>{{ webCurrencyConverter($orderTotals['total_amount']) }}</td>
                                </tr>
                                </tbody>
                            </table>
                        </div>
                        @if($orderDetails['edited_status'] == 1)
                            <div
                                class="p-2 p-sm-3 rounded text-center text-dark fs-14 bg-primary bg-opacity-10 mt-2 mx-2">
                                #{{ translate('Note : Total bill has been updated after the edits.') }}
                            </div>
                        @endif
                    </div>
                </div>

                <div class="modal-body px-sm-4 pt-0 d-none" id="payment-method-section">
                    @include('web-views.order.partials._choose-payment-method-modal', ['order' => $orderDetails])
                </div>

                @if (isset($offlinePaymentMethods) && $offlinePaymentStatus['status'])
                    <div class="modal-body px-sm-4 pt-0 d-none" id="offline-payment-section">
                        <div class="">
                            <button type="button"
                                    class="btn btn-link text-primary p-0 fw-semibold fs-18 lh-1 back-to-payment-method">
                                <i class="fi fi-sr-angle-left"></i> {{ translate('Go Back') }}
                            </button>
                        </div>
                        <form action="{{ route('customer.customer-order-edit-pay-amount') }}" method="post"
                              class="needs-validation form-loading-button-form">
                            @csrf
                            <div class="mx-xl-5">
                                <input type="hidden" name="payment_method" value="offline">
                                <input type="hidden" name="order_id" value="{{ $orderDetails['id'] }}">
                                <input type="hidden" name="payment_platform" value="web">
                                <div class="d-flex justify-content-center mb-2">
                                    <img loading="lazy" decoding="async" width="52"
                                         src="{{ theme_asset(path: 'public/assets/front-end/img/select-payment-method.png') }}"
                                         alt="">
                                </div>
                                <p class="fs-14 text-center">
                                    {{ translate('Pay with any method below and fill in the required information.') }}
                                </p>

                                <select class="form-control pay_offline_method"
                                        id="pay_offline_method_{{ $orderDetails['id'] }}"
                                        data-edit-due="{{ $orderDetails['edit_due_amount'] }}"
                                        data-order-id="{{ $orderDetails['id'] }}" name="payment_by" required>
                                    <option value="" disabled selected>{{ translate('Select Payment Method') }}</option>
                                    @foreach ($offlinePaymentMethods as $method)
                                        <option value="{{ $method->id }}">{{ translate('Payment Method') }}
                                            : {{ $method->method_name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="" id="payment_method_field_{{$orderDetails['id']}}"></div>
                        </form>
                    </div>
                @endif
            </div>
        </div>
    </div>

    <div class="container pt-4 pb-5 rtl">

        <div class="card border-0 box-shadow-lg">
            <div class="card-body py-5">
                <h6 class="text-end small font-bold fs-14">
                    <a href="{{ route('track-order.index') }}">
                        <span class="text-primary"><i class="tio-refresh"></i></span>
                        {{ translate('Clear') }}
                    </a>
                </h6>

                <div class="mx-auto mw-1000">
                    <h2 class="text-center text-capitalize font-bold fs-25">{{ translate('Track Order')}}</h2>

                    <form action="{{route('track-order.result')}}" type="submit" method="get" class="p-3">
                        <div class="row g-3">
                            <div class="col-md-4 col-sm-6">
                                <input class="form-control form-control-sm prepended-form-control" type="text"
                                       name="order_id"
                                       placeholder="{{translate('Order ID')}}" value="{{$orderDetails->id}}" required>
                            </div>
                            <div class="col-md-4 col-sm-6">
                                <input class="form-control form-control-sm prepended-form-control" type="tel"
                                       placeholder="{{translate('Phone number')}}" value="{{ $user_phone }}"
                                       name="phone_number"
                                       required>
                            </div>
                            <div class="col-md-4">
                                <button class="btn btn--primary btn-sm w-100 font-bold" type="submit"
                                        name="trackOrder">{{translate('Track Order')}}</button>
                            </div>
                        </div>
                    </form>

                </div>
                <h6 class="font-weight-bold text-center m-0 pt-5 pb-4">
                    <span class="text-capitalize">{{ translate('Your order')}}</span> <span>:</span> <span
                        class="text-base">{{$orderDetails['id']}}</span>
                </h6>

                <div class="mx-auto mw-1000">
                    <div class="order-track_wrapper d-md-flex d-none justify-content-between gap-3">
                        <ul class="list-inline w-100 order_track-list max-w-380px">
                            @foreach($firstColumn as $statusKey => $statusData)
                                <li class="position-relative z-1 {{ $statusData['status'] ? ($statusKey === 'order_placed' ? 'order-active-placed' : 'order-step-next') : '' }}">
                                    <div class="d-flex align-items-center gap-2 justify-content-between">
                                        <div class="d-flex align-items-center gap-3">
                                            <div
                                                class="icon-svg bg-soft-5 w-50px h-50px min-w-50px rounded-10 d-center">
                                                @include('web-views.order.partials._track-status-icon', ['statusKey' => $statusKey])
                                            </div>
                                            <div class="media-body">
                                                <h6 class="fs-16 text-dark text-nowrap mb-0 text-capitalize">
                                                    {{ $statusData['label'] }}
                                                </h6>
                                                @if($statusData['date_time'])
                                                    <span class="title-semidark fs-14 m-0">
                                                    {{ $statusData['date_time']->format('h:i A, d M Y') }}
                                                </span>
                                                @endif

                                                @if($statusData['is_terminal'] && $statusData['status'])
                                                    <span class="web-text-primary d-block fs-14 m-0">
                                                        @if($statusKey === 'order_canceled')
                                                            {{ translate('Order has been canceled') }}
                                                        @elseif($statusKey === 'order_returned')
                                                            {{ translate('Order has been returned') }}
                                                        @elseif($statusKey === 'order_failed')
                                                            {{ translate('Order processing failed') }}
                                                        @endif
                                                    </span>
                                                @endif
                                            </div>
                                        </div>

                                        @if(!$statusData['is_terminal'] || !$statusData['status'])
                                            <div class="checked-status opacity-0">
                                                <img loading="lazy" decoding="async" width="20" height="20"
                                                     src="{{ theme_asset('public/assets/front-end/img/icons/' . ($statusData['is_terminal'] ? 'cross.png' : 'checked-circle.png')) }}"
                                                     alt="{{ translate('Check') }}">
                                            </div>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ul>

                        <div class="border-left"></div>

                        <ul class="list-inline w-100 order_track-list max-w-380px">
                            @foreach($secondColumn as $statusKey => $statusData)
                                <li class="position-relative z-1 {{ $statusData['status'] ? 'order-step-next' : '' }}">
                                    <div class="d-flex align-items-center gap-2 justify-content-between">
                                        <div class="d-flex align-items-center gap-3">
                                            <div
                                                class="icon-svg bg-soft-5 w-50px h-50px min-w-50px rounded-10 d-center">
                                                @include('web-views.order.partials._track-status-icon', ['statusKey' => $statusKey])
                                            </div>
                                            <div class="media-body">
                                                <h6 class="fs-16 text-dark text-nowrap mb-0 text-capitalize">
                                                    {{ $statusData['label'] }}
                                                </h6>
                                                @if($statusData['date_time'])
                                                    <span class="title-semidark fs-14 m-0">
                                                {{ $statusData['date_time']->format('h:i A, d M Y') }}
                                            </span>
                                                @endif

                                                @if($statusKey === 'order_is_on_the_way' && $statusData['status'] && !$trackOrderArray['is_digital_order'])
                                                    <span class="title-semidark d-block fs-14 m-0">
                                                    {{ translate('Your deliveryman is coming') }}
                                                </span>
                                                @endif

                                                @if($statusData['is_terminal'] && $statusData['status'])
                                                    <span class="web-text-primary d-block fs-14 m-0">
                                                    @if($statusKey === 'order_canceled')
                                                            {{ translate('Order Has been canceled') }}
                                                        @elseif($statusKey === 'order_returned')
                                                            {{ translate('Order has been returned') }}
                                                        @elseif($statusKey === 'order_failed')
                                                            {{ translate('Order processing failed') }}
                                                        @endif
                                                     </span>
                                                @endif
                                            </div>
                                        </div>
                                        @if($statusData['status'])
                                            <div class="checked-status opacity-0">
                                                <img loading="lazy" decoding="async" width="20" height="20"
                                                     src="{{ theme_asset('public/assets/front-end/img/icons/' . ($statusData['is_terminal'] ? 'cross.png' : 'checked-circle.png')) }}"
                                                     alt="{{ translate('Check') }}">
                                            </div>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    </div>

                    <div class="order-track_wrapper d-md-none">
                        <ul class="list-inline order_track-list">
                            @foreach ($visibleStatuses as $statusKey => $statusData)
                                <li class="position-relative z-1 {{ $statusData['status'] ? ($statusKey === 'order_placed' ? 'order-active-placed' : 'order-step-next') : '' }}">
                                    <div class="d-flex align-items-center gap-2 justify-content-between">
                                        <div class="d-flex align-items-center gap-3">
                                            <div
                                                class="icon-svg bg-soft-5 w-50px h-50px min-w-50px rounded-10 d-center">
                                                @include('web-views.order.partials._track-status-icon', ['statusKey' => $statusKey])
                                            </div>

                                            <div class="media-body">
                                                <h6 class="fs-16 text-dark text-nowrap mb-0 text-capitalize">
                                                    {{ $statusData['label'] }}
                                                </h6>

                                                @if ($statusData['date_time'])
                                                    <span class="title-semidark fs-14 m-0">
                                                    {{ $statusData['date_time']->format('h:i A, d M Y') }}
                                                </span>
                                                @endif

                                                @if ($statusKey === 'order_is_on_the_way' && $statusData['status'] && !$trackOrderArray['is_digital_order'])
                                                    <span class="title-semidark d-block fs-14 m-0">
                                                    {{ translate('Your deliveryman is coming') }}
                                                </span>
                                                @endif

                                                @if ($statusData['is_terminal'] && $statusData['status'])
                                                    <span class="web-text-primary d-block fs-14 m-0">
                                                @if ($statusKey === 'order_canceled')
                                                            {{ translate('Order has been canceled') }}
                                                        @elseif ($statusKey === 'order_returned')
                                                            {{ translate('Order has been returned') }}
                                                        @elseif ($statusKey === 'order_failed')
                                                            {{ translate('Order processing failed') }}
                                                        @endif
                                                </span>
                                                @endif
                                            </div>
                                        </div>
                                        @if ($statusData['status'])
                                            <div class="checked-status opacity-0">
                                                <img loading="lazy" decoding="async" width="20" height="20"
                                                     src="{{ theme_asset('public/assets/front-end/img/icons/' . ($statusData['is_terminal'] ? 'cross.png' : 'checked-circle.png')) }}"
                                                     alt="{{ translate('Check') }}">
                                            </div>
                                        @endif
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </div>

                @if(!empty($deliveryPartnerTracking))
                    <div class="border rounded bg-white p-3 mt-4">
                        @include('web-views.partials._delivery-partner-info', ['showTrackingLink' => false])
                    </div>
                @endif

                <div class="text-center pt-4 d-flex flex-wrap justify-content-center gap-2">
                    <a class="btn btn--primary btn-sm text-capitalize" href="#order-details"
                       data-toggle="modal">{{ translate('View order details')}}</a>
                    @if(!empty($deliveryPartnerTracking['tracking_url']))
                        <a class="btn btn-outline-primary btn-sm text-capitalize" href="{{ $deliveryPartnerTracking['tracking_url'] }}"
                           target="_blank" rel="noopener">{{ translate('Track with delivery partner') }}</a>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="digital_product_order_otp_verify" tabindex="-1"
         aria-labelledby="digital_product_order_otp_verifyLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header border-0">
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body">
                </div>
            </div>
        </div>
    </div>


    <span id="route-digital-product-download-otp-reset"
          data-url="{{ route('digital-product-download-otp-reset') }}"></span>

@endsection

@push('script')
    <script
        src="{{theme_asset(path: 'public/assets/front-end/vendor/nouislider/distribute/nouislider.min.js')}}" defer></script>
    <script src="{{ theme_asset(path: 'public/assets/front-end/js/tracking.js') }}" defer></script>
    <script src="{{ theme_asset(path: 'public/assets/front-end/js/payment.js') }}" defer></script>
@endpush

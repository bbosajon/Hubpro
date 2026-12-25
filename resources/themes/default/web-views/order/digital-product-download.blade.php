@extends('layouts.front-end.app')

@section('title', translate('Download Digital Product'))

@push('css_or_js')
    <meta property="og:image" content="{{$web_config['web_logo']['path']}}"/>
    <meta property="og:title" content="{{$web_config['company_name']}} "/>
    <meta property="og:url" content="{{config('app.url')}}">
    <meta property="og:description" content="{{ $web_config['meta_description'] }}">
    <meta property="twitter:card" content="{{getStorageImages(path: $web_config['web_logo'])}}"/>
    <meta property="twitter:title" content="{{$web_config['company_name']}}"/>
    <meta property="twitter:url" content="{{config('app.url')}}">
    <meta property="twitter:description" content="{{ $web_config['meta_description'] }}">
    <link rel="stylesheet" media="screen" href="{{theme_asset(path: 'public/assets/front-end/vendor/nouislider/distribute/nouislider.min.css')}}"/>
    <link rel="stylesheet" href="{{ theme_asset(path: 'public/assets/front-end/plugin/intl-tel-input/css/intlTelInput.css') }}">
@endpush

@section('content')
    <div class="container pt-4 pb-5 rtl">
        <div class="card border-0 box-shadow-lg">
            <div class="card-body py-5">

                <div class="mx-auto mw-1000">
                    <h2 class="text-center font-bold fs-20 pb-3">{{ translate('Download your product')}}</h2>

                    <form action="{{ route('digital-product-download-pos.index') }}" type="submit" method="get" class="py-5 border p-4 rounded mb-5">
                        <div class="row g-3">
                            <div class="col-md-5 col-sm-6">
                                <input class="form-control form-control-sm prepended-form-control" type="text" name="order_id"
                                       placeholder="{{ translate('Order ID') }}" value="{{ request('order_id') }}" required>
                            </div>
                            <div class="col-md-5 col-sm-6">
                                <input class="form-control form-control-sm prepended-form-control" type="email"
                                       placeholder="{{ translate('Email Address') }}" value="{{ request('email') }}" name="email"
                                       required>
                            </div>
                            <div class="col-md-2">
                                <button class="btn btn--primary btn-sm w-100 font-bold" type="submit">
                                    {{ isset($order) ? translate('Verified') : translate('Verify') }}
                                </button>
                            </div>
                        </div>
                    </form>


                    @if(isset($orderDetails))
                        @if($isDigitalProductExist != 0)
                            @if($isDigitalProductReadyCount == 0)
                                <div class="rounded px-3 py-3 fs-15 text-base font-weight-medium custom-light-primary-color mb-3 d-flex align-items-center gap-3">
                                    <img loading="lazy" decoding="async" src="{{ theme_asset('public/assets/front-end/img/icons/info-light.svg') }}" alt="" class="px-2">
                                    <span>
                                        {{ translate('Your digital product is ready.') }}
                                            {{ translate('Once the seller uploads it, download here with your order info.') }}
                                            {{ translate('If the download fails, wait a moment or contact admin via') }}

                                            @if(auth('customer')->check())
                                                <a class="text-base fw-bold text-underline" href="{{route('account-tickets')}}">
                                                {{ translate('Support ticket')}}
                                            </a>
                                            @else
                                                <a class="text-base fw-bold text-underline" href="{{route('customer.auth.login')}}">
                                                {{ translate('Support ticket')}}
                                            </a>
                                            @endif
                                    </span>
                                </div>
                            @else
                                <div class="d-flex flex-column gap-2 bg-secondary p-4 rounded border">
                                    @foreach($orderDetails as $index => $orderDetail)
                                        <div class="d-flex justify-content-between align-items-center gap-2">
                                            <div class="d-flex justify-content-between align-items-center gap-2">
                                                <img loading="lazy" decoding="async" width="50" src="{{ getValidImage(path: 'storage/app/public/product/thumbnail/'.$orderDetail->product->thumbnail, type: 'product') }}" alt="" class="border rounded">
                                                <a class="fs-13 font-semi-bold" href="{{ route('product', $orderDetail->product->slug) }}">
                                                    {{ $orderDetail->product->name }}
                                                </a>
                                            </div>
                                            <div>
                                                @php($productDetails = json_decode($orderDetail->product_details, true))

                                                @if($productDetails['digital_product_type'] == 'ready_product')
                                                    <?php
                                                        $fileExist = $downloadableLines[$orderDetail->id] ?? false;
                                                        $fileName = $productDetails['digital_file_ready'];
                                                    ?>
                                                    @if ($fileExist)
                                                        <span class="btn p-0 action-digital-product-download-track-order" data-toggle="tooltip" title="{{ translate('Download') }}" data-link="{{ route('digital-product-download', $orderDetail->id) }}">
                                                            <img loading="lazy" decoding="async" src="{{ theme_asset(path: 'public/assets/front-end/img/icons/download-green.svg') }}" alt="">
                                                        </span>
                                                    @else
                                                        <a class="btn p-0" data-toggle="tooltip" title="{{ translate('Not found') }}" href="javascript:" disabled>
                                                            <img loading="lazy" decoding="async" src="{{ theme_asset(path: 'public/assets/front-end/img/icons/download-green.svg') }}" alt="">
                                                        </a>
                                                    @endif
                                                @elseif($productDetails['digital_product_type'] == 'ready_after_sell')
                                                    @if($orderDetail->digital_file_after_sell)
                                                        <?php
                                                            $fileName = $orderDetail['digital_file_after_sell'];
                                                            $fileExist = $downloadableLines[$orderDetail->id] ?? false;
                                                        ?>
                                                        <span class="btn p-0 action-digital-product-download-track-order" data-toggle="tooltip" title="{{ translate('Download') }}" data-link="{{ route('digital-product-download', $orderDetail->id) }}">
                                                            <img loading="lazy" decoding="async" src="{{ theme_asset(path: 'public/assets/front-end/img/icons/download-green.svg') }}" alt="">
                                                        </span>
                                                    @else
                                                        <a class="btn p-0" href="javascript:" data-toggle="tooltip" title="{{ translate('Product not uploaded yet') }}" disabled>
                                                            <img loading="lazy" decoding="async" src="{{ theme_asset(path: 'public/assets/front-end/img/icons/download-green.svg') }}" alt="">
                                                        </a>
                                                    @endif
                                                @endif

                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        @else
                            <div class="rounded px-3 py-3 fs-15 text-base font-weight-medium custom-light-primary-color mb-3 d-flex align-items-center gap-3">
                                <img loading="lazy" decoding="async" src="{{ theme_asset('public/assets/front-end/img/icons/info-light.svg') }}" alt="" class="px-2">
                                <span>
                                    {{ translate('You have no digital products in your order') }}
                                </span>
                            </div>
                        @endif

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
    <script src="{{ theme_asset(path: 'public/assets/front-end/js/tracking.js') }}" defer></script>
@endpush

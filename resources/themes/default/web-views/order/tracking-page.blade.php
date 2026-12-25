@extends('layouts.front-end.profile')

@section('title', translate('Track Order Result'))

@push('css_or_js')
    <meta property="og:image" content="{{$web_config['web_logo']['path']}}"/>
    <meta property="og:title" content="{{$web_config['company_name']}} "/>
    <meta property="og:url" content="{{config('app.url')}}">
    <meta property="og:description" content="{{ $web_config['meta_description'] }}">
    <meta property="twitter:card" content="{{$web_config['web_logo']['path']}}"/>
    <meta property="twitter:title" content="{{$web_config['company_name']}}"/>
    <meta property="twitter:url" content="{{config('app.url')}}">
    <meta property="twitter:description" content="{{ $web_config['meta_description'] }}">
    <link rel="stylesheet" media="screen" href="{{theme_asset(path: 'public/assets/front-end/vendor/nouislider/distribute/nouislider.min.css')}}"/>
@endpush

@section('content')
    <div class="container rtl pt-4 pb-5 text-align-direction tracking-page">
        <div class="card border-0 box-shadow-lg">
            <div class="card-body py-5">
                <div class="">
                    <h6 class="text-end small mb-0 font-bold fs-14">
                        <a href="{{ $trackClearUrl }}">
                            <span class="text-primary"><i class="tio-refresh"></i></span>
                            {{ translate('Clear') }}
                        </a>
                    </h6>
                </div>
                <div class="mw-1000 mx-auto">
                    <h3 class="text-center text-capitalize fw-semibold fs-25">{{translate('Track Order')}}</h3>
                    @include('web-views.partials._profile-module-tabs')

                    <form action="{{ $trackResultUrl }}" type="submit" method="get" class="p-3">

                        @if(session()->has('Error'))
                            <div class="alert alert-danger alert-block">
                                <span type="" class="closet __closet" data-dismiss="alert">×</span>
                                <strong>{{ session()->get('Error') }}</strong>
                            </div>
                        @endif
                        <div class="bg-section2 p-xl-4 p-3 rounded">
                            <div class="row g-3 p-xxl-3 p-lg-2 p-0 justify-content-between">
                                <div class="col-lg-5 col-md-4 col-sm-6">
                                    <input class="form-control form-control-sm prepended-form-control" type="number" value="{{ $typedOrderId ?? '' }}" name="order_id"
                                        placeholder="{{translate('Order ID')}}" required>
                                </div>
                                <div class="col-lg-5 col-md-4 col-sm-6">
                                    <input class="form-control form-control-sm prepended-form-control" name="phone_number" type="tel" value="{{ $typedPhoneNumber ?? '' }}"
                                        placeholder="{{ translate('Phone number') }}" required>
                                </div>
                                <div class="col-lg-2 col-md-3">
                                    <button class="btn btn--primary btn-sm w-100 font-bold" type="submit" name="trackOrder">{{translate('Track Order')}}</button>
                                </div>
                            </div>
                        </div>
                        <div class="mt-5 pt-md-5 mx-auto text-center max-width-350px">
                            <img loading="lazy" decoding="async" class="mb-2" src="{{theme_asset(path: 'public/assets/front-end/img/track-truck.svg')}}" alt="">
                            <div class="opacity-50">
                                {{translate('Enter your order ID & phone number to get delivery updates')}}
                            </div>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

@endsection


@push('script')
    <script src="{{theme_asset(path: 'public/assets/front-end/vendor/nouislider/distribute/nouislider.min.js')}}" defer></script>
@endpush

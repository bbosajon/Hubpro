@php use App\Utils\Helpers; @endphp
@extends('theme-views.layouts.profile')
@section('title', translate('Coupons').' | '.$web_config['company_name'].' '.translate('eCommerce'))
@section('content')
    <main class="main-content d-flex flex-column gap-3 py-3 mb-5">
        <div class="container">
            <div class="row g-3">
                @include('theme-views.partials._profile-aside')
                <div class="col-lg-9">
                    <div class="card h-100">
                        <div class="card-body p-lg-4">
                            <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
                                <h5>{{translate('Coupons')}}</h5>
                                <a href="{{ route('user-profile') }}"
                                   class="btn-link text-secondary d-flex align-items-baseline">
                                    <i class="bi bi-chevron-left fs-12"></i> {{translate('Go Back')}}
                                </a>
                            </div>
                            @include('theme-views.partials._profile-module-tabs')

                            <div class="mt-4">
                                <div class="row g-3">
                                    @foreach ($coupons as $item)
                                        <div class="col-md-6">
                                            <div class="ticket-box">
                                                <div class="ticket-start">
                                                    @if ($item->coupon_type == "free_delivery")
                                                        <img loading="lazy" decoding="async" width="30"
                                                             src="{{ theme_asset('assets/img/icons/bike.png') }}"
                                                             alt="">
                                                    @elseif ($item->discount_type == "percentage")
                                                        <img loading="lazy" decoding="async" width="30"
                                                             src="{{ theme_asset('assets/img/icons/fire.png') }}"
                                                             alt="">
                                                    @elseif ($item->discount_type == "amount")
                                                        <img loading="lazy" decoding="async" width="30"
                                                             src="{{ theme_asset('assets/img/icons/dollar.png') }}"
                                                             alt="">
                                                    @endif
                                                    <h2 class="ticket-amount">
                                                        @if ($item->coupon_type == "free_delivery")
                                                            {{ translate('Free Delivery') }}
                                                        @else
                                                            {{ ($item->discount_type == 'percentage')? $item->discount.'%'.translate('OFF') : webCurrencyConverter($item->discount)}}
                                                        @endif
                                                    </h2>
                                                    <p class="text-capitalize">
                                                        {{ translate('On') }}
                                                        @if($item->seller_id == '0')
                                                            {{ translate('All shops') }}
                                                        @elseif($item->seller_id == NULL)
                                                            <a class="shop-name" href="{{route('vendor-shop',['slug'=>getInHouseShopConfig(key:'slug')])}}">
                                                                {{ getInHouseShopConfig(key:'name') }}
                                                                @include('theme-views.partials._verified-badge', ['isVerified' => isInHouseShopVerified(), 'size' => 14])
                                                            </a>
                                                        @else
                                                            <a class="shop-name"
                                                               href="{{isset($item->seller->shop) ? route('vendor-shop',['slug'=>$item->seller->shop['slug']]) : 'javascript:'}} ">
                                                                {{ isset($item->seller->shop) ? $item->seller->shop->name : translate('Not found') }}
                                                                @include('theme-views.partials._verified-badge', ['isVerified' => $item->hasVerifiedShopBadge(), 'size' => 14])
                                                            </a>
                                                        @endif
                                                    </p>
                                                </div>
                                                <div class="ticket-border"></div>
                                                <div class="ticket-end click-to-copy-code-div">
                                                    <button
                                                        class="ticket-welcome-btn click-to-copy-code"
                                                        data-copy-code="{{ $item->code }}" data-copy-message="{{ translate('Coupon copied') }}">{{ $item->code }}
                                                    </button>
                                                    <h6>{{ translate('Valid till') }} {{ $item->expire_date->format('d M, Y') }}</h6>
                                                    <p class="m-0">{{ translate('Available from minimum purchase') }} {{webCurrencyConverter($item->min_purchase)}}</p>
                                                </div>
                                            </div>
                                        </div>
                                    @endforeach

                                    @if(count($coupons) == 0)
                                        <div class="d-flex justify-content-center align-items-center">
                                            <div class="d-flex flex-column justify-content-center align-items-center gap-2 py-5 w-100">
                                                <img loading="lazy" decoding="async" width="80" class="mb-3" src="{{ theme_asset('assets/img/empty-state/empty-coupon.svg') }}" alt="">
                                                <h5 class="text-center text-muted">
                                                    {{ translate('No coupon available') }}!
                                                </h5>
                                            </div>
                                        </div>
                                    @endif

                                    <div class="col-md-12 mt-5">
                                        {{ $coupons->links() }}
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </main>
@endsection

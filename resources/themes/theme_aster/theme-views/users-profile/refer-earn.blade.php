@extends('theme-views.layouts.profile')
@section('title', translate('Refer & Earn').' | '.$web_config['company_name'].' '.translate('eCommerce'))
@section('content')
    <main class="main-content d-flex flex-column gap-3 py-3 mb-5">
        <div class="container">
            <div class="row g-3">
                @include('theme-views.partials._profile-aside')
                <div class="col-lg-9">
                    <div class="card h-100">
                        <div class="card-body p-lg-4">
                            <div class="d-flex flex-wrap align-items-center justify-content-between gap-3">
                                <h5 class="text-capitalize">{{translate('Refer & Earn')}}</h5>
                            </div>
                            <div class="mt-4">
                                <div class="refer_and_earn_section">

                                    <div class="d-flex justify-content-center align-items-center py-2 mb-3">
                                        <div class="banner-img">
                                            <img loading="lazy" decoding="async" class="img-fluid" alt="" width="300"
                                                 src="{{ theme_asset('assets/img/icons/refer-and-earn.png') }}">
                                        </div>
                                    </div>

                                    <div class="mb-4">
                                        <h5 class="primary-heading mb-2">{{ translate('Invite your friends & businesses') }}</h5>
                                        <p class="secondary-heading">{{ translate('Copy your code and share it with your friends') }}</p>
                                    </div>

                                    <div class="row justify-content-center">
                                        <div class="col-md-10">
                                            <div class="d-m-flex align-items-center gap-3">
                                                <div class="refer_code_box flex-grow-1">
                                                    <div class="refer_code click-to-copy-code"
                                                         data-copy-code="{{$customer_detail->referral_code}}">{{ $customer_detail->referral_code }}</div>
                                                    <span class="click-to-copy-code" data-copy-code="{{$customer_detail->referral_code}}">
                                                        <i class="fi fi-sr-clone fs-18 text-primary cursor-pointer"></i>
                                                    </span>
                                                </div>

                                                <h4 class="share-icons-heading mt-3 text-capitalize">{{ translate('Share via') }}</h4>
                                                <div class="d-flex justify-content-center align-items-center share-on-social">
                                                    <a href="https://api.whatsapp.com/send?text={{ rawurlencode($referralShareText.' '.$referralShareLink) }}" target="_blank">
                                                        <img loading="lazy" decoding="async" src="{{ theme_asset('assets/img/icons/whatsapp.png') }}" alt="">
                                                    </a>
                                                    <a href="mailto:?subject={{ rawurlencode(translate('Referral code')) }}&body={{ rawurlencode($referralShareText.' '.$referralShareLink) }}" target="_blank">
                                                        <img loading="lazy" decoding="async" src="{{ theme_asset('assets/img/icons/gmail.png') }}" alt="">
                                                    </a>
                                                    <a href="javascript:"
                                                       class="click-to-copy-code" data-copy-code="{{route('home')}}?referral_code={{ $customer_detail->referral_code }}">
                                                        <img loading="lazy" decoding="async" src="{{ theme_asset('assets/img/icons/share.png') }}" alt="">
                                                    </a>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-md-10">
                                            <div class="information-section">
                                                <h4 class="text-bold d-flex align-items-center"><span class="custom-info-icon">i</span>{{ translate('How it works') }}?</h4>
                                                <ul>
                                                    <li>
                                                        <span class="item-custom-index">1</span>
                                                        <span class="item-custom-text">{{ translate('Invite your friends & businesses') }}</span>
                                                    </li>
                                                    <li>
                                                        <span class="item-custom-index">2</span>
                                                        <span class="item-custom-text">{{ translate('They register on :company with a special offer', ['company' => $web_config['company_name']]) }}</span>
                                                    </li>
                                                    <li>
                                                        <span class="item-custom-index">3</span>
                                                        <span class="item-custom-text">{{ translate('You earn your reward') }}</span>
                                                    </li>
                                                </ul>
                                            </div>
                                        </div>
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

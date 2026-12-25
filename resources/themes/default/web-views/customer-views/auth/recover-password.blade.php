@extends('layouts.front-end.profile')

@section('title', translate('Forgot password'))
@php($recaptcha = getWebConfig(name: 'recaptcha'))
@section('content')
    <div class="container py-4 py-lg-5 my-4 text-align-direction">
        <div class="row justify-content-center">
            <div class="col-lg-10 col-xl-9 login-card recover-password-card">
                <div class="row align-items-center">
                    <div class="col-lg-6 recover-password-intro">
                        <div class="d-flex justify-content-center align-items-center flex-column text-center">
                            <img src="{{ theme_asset(path: 'public/assets/front-end/img/icons/locked-icon.svg') }}" alt=""
                                 class="w-70px">
                            <h2 class="font-bold fs-20 fs-18-mobile mt-4 mb-2">
                                {{ translate('Forgot your password') }}?
                            </h2>
                            <p class="fs-14 text-muted mb-0">
                                {{ translate('Change your password in three easy steps.') }}
                                {{ translate('This helps to keep your new password secure.') }}
                            </p>
                        </div>

                        <ol class="list-unstyled recover-password-steps my-4 mb-lg-0">
                            @if ($verification_by === 'email')
                                <li class="d-flex align-items-start gap-2 fs-14">
                                    <span class="recover-password-step-number">1</span>
                                    <span class="text-body">{{ translate('Use your registered email.') }}</span>
                                </li>
                                <li class="d-flex align-items-start gap-2 fs-14">
                                    <span class="recover-password-step-number">2</span>
                                    <span class="text-body">{{ translate('We will send you a password reset link to your email') }}.</span>
                                </li>
                                <li class="d-flex align-items-start gap-2 fs-14">
                                    <span class="recover-password-step-number">3</span>
                                    <span class="text-body">{{ translate('Open the link to change your password on our secure website.') }}</span>
                                </li>
                            @else
                                <li class="d-flex align-items-start gap-2 fs-14">
                                    <span class="recover-password-step-number">1</span>
                                    <span class="text-body">{{ translate('Use your registered phone.') }}</span>
                                </li>
                                <li class="d-flex align-items-start gap-2 fs-14">
                                    <span class="recover-password-step-number">2</span>
                                    <span class="text-body">{{ translate('We will send you a temporary OTP to your phone') }}.</span>
                                </li>
                                <li class="d-flex align-items-start gap-2 fs-14">
                                    <span class="recover-password-step-number">3</span>
                                    <span class="text-body">{{ translate('Use the OTP code to change your password on our secure website.') }}</span>
                                </li>
                            @endif
                        </ol>
                    </div>
                    <div class="col-lg-6 recover-password-form">
                        <form class="needs-validation" action="{{ route('customer.auth.forgot-password') }}"
                              method="post" id="customer-forgot-password-form">
                            @csrf
                            <div class="form-group">
                                @if ($verification_by === 'email')
                                    <label for="recover-identity" class="font-semi-bold">
                                        {{ translate('Email') }}
                                    </label>
                                    <input class="form-control" type="email" name="identity" id="recover-identity" required
                                           autocomplete="email" placeholder="{{ translate('Enter your email address') }}">
                                    <div class="invalid-feedback">
                                        {{ translate('Please provide valid email address') }}
                                    </div>
                                @else
                                    <label for="recover-identity" class="font-semi-bold">
                                        {{ translate('Phone') }}
                                    </label>
                                    <input class="form-control clean-phone-input-value" type="text" name="identity"
                                           id="recover-identity" required autocomplete="tel"
                                           placeholder="{{ translate('Enter your phone number') }}">
                                    <small class="d-block fs-12 text-muted mt-1">
                                        * {{ translate('Must use country code before phone number') }}
                                    </small>
                                    <div class="invalid-feedback">
                                        {{ translate('Please provide valid phone number') }}
                                    </div>
                                @endif
                            </div>

                            @if ($web_config['firebase_otp_verification'] && $web_config['firebase_otp_verification']['status'])
                                <div class="generate-firebase-auth-recaptcha" id="firebase-auth-recaptcha-{{ rand(111, 999) }}"></div>
                            @elseif(isset($recaptcha) && $recaptcha['status'] == 1)
                                <div class="dynamic-default-and-recaptcha-section">
                                    <input type="hidden" name="g-recaptcha-response" class="render-grecaptcha-response"
                                           data-input="#login-default-captcha-section"
                                           data-default-captcha="#login-default-captcha-section" data-action="customer_auth"
                                    >

                                    <div class="default-captcha-container d-none" id="login-default-captcha-section"
                                         data-placeholder="{{ translate('Enter ReCAPTCHA value') }}"
                                         data-base-url="{{ route('g-recaptcha-session-store') }}"
                                         data-session="{{ 'default_recaptcha_id_customer_auth' }}"
                                    >
                                    </div>
                                </div>
                            @else
                                <div class="default-captcha-container"
                                     data-placeholder="{{ translate('Enter ReCAPTCHA value') }}"
                                     data-base-url="{{ route('g-recaptcha-session-store') }}"
                                     data-session="{{ 'default_recaptcha_id_customer_auth' }}"
                                >
                                </div>
                            @endif

                            <button class="btn btn--primary btn-block btn-shadow font-semi-bold" type="submit">
                                {{ $verification_by === 'email' ? translate('Send reset link') : translate('Send OTP') }}
                            </button>
                        </form>

                        <div class="text-center mt-4 fs-14">
                            <a href="{{ route('customer.auth.login') }}" class="text-primary font-semi-bold">
                                {{ translate('Back to login') }}
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

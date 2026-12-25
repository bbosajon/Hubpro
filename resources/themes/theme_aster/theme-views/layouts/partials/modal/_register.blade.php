<div class="modal fade max-z-index-for-auth-modal" id="registerModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header border-0 pb-0">
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body px-4 px-lg-5">
                <div class="mb-4 text-center">
                    <img alt="" class="dark-support max-height-60px w-auto"
                         src="{{ getStorageImages(path: $web_config['web_logo'], type: 'logo') }}">
                </div>
                <div class="mb-4">
                    <h2 class="mb-2">{{ translate('Sign up') }}</h2>
                    <p class="text-muted">
                        {{ translate('Want To') }}
                        <span class="text-primary link-hover-base fw-bold" data-bs-toggle="modal" data-bs-target="#loginModal">
                            {{ translate('Login') }}
                        </span> {{ translate('Your Account') }} ?
                    </p>
                </div>
                <form action="{{ route('customer.auth.sign-up') }}" method="POST" id="customer-form"
                      enctype="multipart/form-data">
                    @csrf
                    <div class="custom-scrollbar height-45vh">
                        <div class="row">
                            <div class="col-sm-6">
                                <div class="form-group mb-4">
                                    <label class="text-capitalize" for="f_name"> {{ translate('First Name') }}</label>
                                    <input type="text" id="f_name" name="f_name" class="form-control"
                                           placeholder="{{ translate('Ex') }}: John"
                                           value="{{ old('f_name') }}" required/>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="form-group mb-4">
                                    <label class="text-capitalize" for="l_name">{{ translate('Last Name') }}</label>
                                    <input type="text" id="l_name" name="l_name" value="{{ old('l_name') }}"
                                           class="form-control"
                                           placeholder="{{ translate('Ex') }}: Doe" required/>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="form-group mb-4">
                                    <label for="r_email">{{ translate('Email') }}</label>
                                    <input type="text" id="r_email" value="{{ old('email') }}" name="email"
                                           class="form-control"
                                           placeholder="{{ translate('Enter email or phone number') }}"
                                           autocomplete="off"
                                           required/>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="form-group mb-4">
                                    <label for="phone">{{ translate('Phone') }}</label>
                                    <input type="tel" id="phone" value="{{ old('phone') }}"
                                           class="form-control phone-input-with-country-picker" name="phone"
                                           placeholder="{{ translate('Enter phone number') }}" required/>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="mb-4">
                                    @php($randomLabelId=rand(1111, 9999))
                                    <label for="password-{{ $randomLabelId }}">
                                        {{ translate('Password') }}
                                        <span class="text-danger mx-1 password-error"></span>
                                    </label>
                                    <div class="input-inner-end-ele">
                                        <input type="password" id="password-{{ $randomLabelId }}" name="password"
                                               class="form-control"
                                               placeholder="{{ translate('Minimum 8 characters long') }}"
                                               autocomplete="off" required/>
                                        <i class="bi bi-eye-slash-fill togglePassword"></i>
                                    </div>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="mb-4">
                                    <label class="text-capitalize"
                                           for="confirm_password-{{ $randomLabelId }}">
                                        {{ translate('Confirm password') }}
                                    </label>
                                    <div class="input-inner-end-ele">
                                        <input type="password" id="confirm_password-{{ $randomLabelId }}"
                                               class="form-control" name="con_password"
                                               placeholder="{{ translate('Minimum 8 characters long') }}"
                                               autocomplete="off" required/>
                                        <i class="bi bi-eye-slash-fill togglePassword"></i>
                                    </div>
                                </div>
                            </div>
                            @if ($web_config['ref_earning_status'])
                                <div class="col-sm-12">
                                    <div class="mb-4">
                                        <div class="form-group">
                                            <label class="form-label form--label text-capitalize"
                                                   for="referral_code">{{ translate('Refer code') }} <small
                                                    class="text-muted">({{ translate('Optional') }})</small></label>
                                            <input type="text" id="referral_code" class="form-control"
                                                   name="referral_code"
                                                   placeholder="{{ translate('Use referral code') }}">
                                        </div>
                                    </div>
                                </div>
                            @endif
                        </div>

                        @php($recaptcha = getWebConfig(name: 'recaptcha'))

                        @if ($web_config['firebase_otp_verification'] && $web_config['firebase_otp_verification']['status'])
                            <div class="generate-firebase-auth-recaptcha" id="firebase-auth-recaptcha-{{ rand(111, 999) }}"></div>
                        @elseif(isset($recaptcha) && $recaptcha['status'] == 1)
                            <div class="dynamic-default-and-recaptcha-section">
                                <input type="hidden" name="g-recaptcha-response" class="render-grecaptcha-response"
                                       data-action="customer_auth" data-input="#register-default-captcha-section"
                                       data-default-captcha="#register-default-captcha-section">

                                <div class="default-captcha-container d-none" id="register-default-captcha-section"
                                     data-placeholder="{{ translate('Enter ReCAPTCHA value') }}"
                                     data-base-url="{{ route('g-recaptcha-session-store') }}"
                                     data-session="{{ 'default_recaptcha_id_customer_auth' }}">
                                </div>
                            </div>
                        @else
                            <div class="default-captcha-container"
                                 data-placeholder="{{ translate('Enter ReCAPTCHA value') }}"
                                 data-base-url="{{ route('g-recaptcha-session-store') }}"
                                 data-session="{{ 'default_recaptcha_id_customer_auth' }}">
                            </div>
                        @endif

                        <div class="d-flex justify-content-center mt-4">
                            <label for="input-checked" class="d-flex gap-1 align-items-center mb-0 user-select-none">
                                <input type="checkbox" id="input-checked" required/>
                                {{ translate('I agree with the') }}
                                <a href="{{ route('business-page.view', ['slug' => 'terms-and-conditions']) }}"
                                   class="text-info text-capitalize">
                                    {{ translate('Terms & Conditions') }}
                                </a>
                            </label>
                        </div>
                    </div>

                    <div class="d-flex justify-content-center mt-4 mb-3">
                        <button type="submit" id="customer-sign-up-btn" class="btn btn-primary px-5 text-capitalize" disabled>{{ translate('Sign up') }}</button>
                    </div>
                </form>

                @if ($web_config['social_login_text'])
                    <p class="text-center text-muted">{{ translate('Or continue with') }}</p>
                @endif

                <div class="d-flex justify-content-center gap-3 align-items-center flex-wrap pb-3">
                    @if (isset($web_config['customer_login_options']['social_login']) &&
                            $web_config['customer_login_options']['social_login']
                    )
                        @foreach ($web_config['customer_social_login_options'] as $socialLoginServiceKey => $socialLoginService)
                            @if ($socialLoginService && $socialLoginServiceKey != 'apple')
                                <a href="{{ route('customer.auth.service-login', $socialLoginServiceKey) }}">
                                    <img loading="lazy" decoding="async" width="35"
                                         src="{{ theme_asset('assets/img/svg/' . $socialLoginServiceKey . '.svg') }}"
                                         alt="" class="dark-support"/>
                                </a>
                            @endif
                        @endforeach
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>

@push('script')
    <script>
        "use strict";
        $(function () {
            let syncSignUpBtn = function () {
                $('#customer-sign-up-btn').prop('disabled', !$('#input-checked').is(':checked'));
            };
            $(document).on('change', '#input-checked', syncSignUpBtn);
            syncSignUpBtn();
        });
        $('#customer-form').submit(function (event) {
            event.preventDefault();
            let formData = $(this).serialize();

            $.ajax({
                type: 'POST',
                url: $(this).attr('action'),
                data: formData,
                beforeSend: function () {
                    $("#loading").addClass("d-grid");
                },
                success: function (response) {
                    if (response.errors) {
                        for (let index = 0; index < response.errors.length; index++) {
                            toastMagic.error(response.errors[index].message);
                        }
                    } else if (response.error) {
                        toastMagic.error(response.error);
                    } else if (response.status === 1) {
                        toastMagic.success(response.message);
                    }

                    if (response?.redirect_url) {
                        window.location.href = response.redirect_url;
                    }
                },
                error: function (xhr) {
                    $("#loading").removeClass("d-grid");

                    if (xhr.responseJSON && xhr.responseJSON.error) {
                        toastMagic.error(xhr.responseJSON.error);
                    } else if (xhr.responseJSON && xhr.responseJSON.errors) {
                        $.each(xhr.responseJSON.errors, function (key, value) {
                            toastMagic.error(value.message ?? value);
                        });
                    } else {
                        toastMagic.error($("#text-validate-translate").data("something-went-wrong"));
                    }
                },
                complete: function () {
                    $("#loading").removeClass("d-grid");
                }
            });
        });
    </script>

    <script src="{{ theme_asset('assets/js/password-strength.js') }}" defer></script>
@endpush

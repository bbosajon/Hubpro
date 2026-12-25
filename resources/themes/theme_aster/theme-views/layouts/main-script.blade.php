@php($recaptcha = getWebConfig(name: 'recaptcha'))
<span id="get-google-recaptcha-key"
data-value="{{ isset($recaptcha) && $recaptcha['status'] == 1 ? $recaptcha['site_key'] : '' }}"
data-default-captcha-required="{{ session(\App\Enums\SessionKey::DEFAULT_CAPTCHA_REQUIRED) ? 1 : 0 }}"></span>

<script src="{{ theme_asset('assets/js/jquery-3.6.0.min.js') }}"></script>
<script src="{{ theme_asset('assets/js/bootstrap.bundle.min.js') }}"></script>
<script src="{{ dynamicAsset(path: 'public/assets/front-end/js/header-dropdown-autoclose.js') }}" defer></script>
<script src="{{ dynamicAsset(path: 'public/assets/backend/libs/jquery-validate/jquery.validate.min.js') }}" defer></script>
<script src="{{ theme_asset('assets/plugins/swiper/swiper-bundle.min.js') }}" defer></script>
<script src="{{ theme_asset('assets/plugins/sweet_alert/sweetalert2.js') }}"></script>
<script src="{{ theme_asset('assets/plugins/magnific-popup-1.1.0/jquery.magnific-popup.js') }}" defer></script>
<script src="{{ theme_asset('assets/plugins/easyzoom/easyzoom.min.js') }}" defer></script>

@php($cookie = $web_config['cookie_setting'] ? json_decode($web_config['cookie_setting']['value'], true) : null)
<script type="application/json" id="main-script-config">{!! json_encode([
    'placeholderImageUrl' => dynamicAsset(path: 'public/assets/new/back-end/img/svg/image-upload.svg'),
    'iconPath' => dynamicAsset(path: 'public/assets/new/back-end/img/icons/file.svg'),
    'confirmTitle' => translate('Are you sure').'?',
    'confirmNo' => translate('No'),
    'confirmYes' => translate('Yes'),
    'primaryColor' => $web_config['primary_color'],
    'cookieTitle' => translate('Your Privacy Matter'),
    'cookieText' => $cookie ? $cookie['cookie_text'] : '',
    'cookieReject' => translate('No thanks'),
    'cookieAccept' => translate('Yes i Accept'),
    'guest' => ! auth('customer')->check(),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
<script src="{{ theme_asset('assets/js/main-script.js') }}" defer></script>

<span id="intl-tel-input-assets"
      data-css="{{ dynamicAsset(path: 'public/assets/backend/libs/intl-tel-input/css/intlTelInput.css') }}"
      data-scripts="{{ json_encode([
          dynamicAsset(path: 'public/assets/backend/libs/intl-tel-input/js/intlTelInput.js'),
          dynamicAsset(path: 'public/assets/backend/libs/intl-tel-input/js/utils.js'),
          dynamicAsset(path: 'public/assets/backend/libs/intl-tel-input/js/intlTelInout-validation.js'),
      ]) }}"></span>
<script src="{{ dynamicAsset(path: 'public/assets/front-end/js/intl-tel-input-loader.js') }}" defer></script>

<script src="{{ theme_asset(path: 'assets/js/spartan-multi-image-picker.min.js') }}" defer></script>
<script src="{{ theme_asset(path: 'assets/js/multiple-image-upload.js') }}" defer></script>
<script src="{{ theme_asset(path: 'assets/js/single-image-upload.js') }}" defer></script>

<script src="{{ dynamicAsset(path: 'public/assets/backend/libs/daterangepicker/moment.min.js') }}" defer></script>
<script src="{{ dynamicAsset(path: 'public/assets/backend/libs/daterangepicker/daterangepicker.min.js') }}" defer></script>

<script src="{{ dynamicAsset(path: 'public/assets/backend/libs/select2/select2.min.js') }}" defer></script>
<script src="{{ dynamicAsset(path: 'public/assets/backend/libs/select2/select-multiple-file.js') }}" defer></script>


<script src="{{ theme_asset('assets/js/storefront-header.js') }}" defer></script>
<script src="{{ theme_asset('assets/js/main.js') }}" defer></script>
<script src="{{ theme_asset('assets/js/slider-swipe.js') }}" defer></script>
<script src="{{ theme_asset('assets/js/popup-banner.js') }}" defer></script>
<script src="{{ theme_asset('assets/js/auction.js') }}" defer></script>

<script src="{{ dynamicAsset(path: 'public/assets/backend/file-validation/polyfills.js') }}" defer></script>
<script src="{{ dynamicAsset(path: 'public/assets/backend/file-validation/just-validate.min.js') }}" defer></script>
<script src="{{ dynamicAsset(path: 'public/assets/backend/file-validation/form-advance-validation.js') }}" defer></script>


@if (isset($recaptcha) && $recaptcha['status'] == 1)
    <script src="https://www.google.com/recaptcha/api.js?render={{ $recaptcha['site_key'] }}" defer></script>
@endif
<script src="{{ dynamicAsset(path: 'public/assets/backend/libs/google-recaptcha/google-recaptcha-init.js') }}" defer></script>

<script src="{{ theme_asset('assets/js/custom.js') }}" defer></script>

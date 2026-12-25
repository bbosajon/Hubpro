<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ Session::get('direction') }}">

<head>
    <meta charset="utf-8">
    <meta name="_token" content="{{ csrf_token() }}">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <meta name="robots" content="nofollow, noindex">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no, viewport-fit=cover">

    <title>@yield('title')@hasSection('title-suffix') | @yield('title-suffix')@endif</title>
    <link rel="shortcut icon" href="{{ getStorageImages(path: getWebConfig(name: 'company_fav_icon'), type: 'backend-logo') }}">

    @include("layouts.vendor.partials._style-partials")

    {!! ToastMagic::styles() !!}

    <link rel="stylesheet" href="{{ dynamicAsset(path: 'public/assets/back-end/css/vendor-v2.css') }}">
    <link rel="stylesheet" href="{{ dynamicAsset(path: 'public/assets/back-end/css/v2-menu-motion.css') }}">

    @stack('css_or_js')
</head>

<body class="footer-offset {{ config('app.mode')=='demo'?'demo':'' }} v2-active">
<div id="page-progress-bar" aria-hidden="true"></div>

@if(config('app.mode')=='demo')
    <noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-TTLMKMHQ"
                      height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>
@endif
<div class="row">
    <div class="col-12 position-fixed z-9999 mt-10rem">
        <div id="loading" class="d--none">
            <div id="loader"></div>
        </div>
    </div>
</div>
@include('layouts.vendor.partials.v2._body')

    <span class="d-none" id="text-validate-translate"
        data-required="{{ translate('This field is required') }}"
        data-file-size-larger="{{ translate('File size is larger') }}"
        data-max-limit-crossed="{{ translate('Max limit crossed') }}"
        data-something-went-wrong="{{ translate('Something went wrong') }}"
        data-passwords-do-not-match="{{ translate('Passwords do not match') }}"
        data-valid-email="{{ translate('Please enter a valid email') }}"
        data-password-validation="{{ translate('Password must be 8+ chars with upper, lower, number & symbol') }}"
        data-file-type-not-allowed="{{ translate('Invalid file type selected') }}"
    ></span>

    @include("layouts.vendor.partials._translator-for-js")
    @include("layouts.vendor.partials._translated-message-container")
    @include("layouts.vendor.partials._script-partials")

    <script src="{{ dynamicAsset(path: 'public/assets/back-end/js/vendor-v2.js') }}"></script>
    <script src="{{ dynamicAsset(path: 'public/assets/back-end/js/v2-menu-motion.js') }}"></script>
    <script src="{{ dynamicAsset(path: 'public/assets/back-end/js/v2-pjax.js') }}"></script>
    <script src="{{ dynamicAsset(path: 'public/assets/back-end/js/page-transition.js') }}"></script>

    @stack("script")
    @stack("script_2")

    @if(config('app.mode')=='demo')
        <script src="{{ dynamicAsset(path: 'public/js/demo.js')}}"></script>
    @endif

    <script>
        if (/MSIE \d|Trident.*rv:/.test(navigator.userAgent)) document.write(
            '<script src="{{ dynamicAsset(path: 'public/assets/back-end') }}/vendor/babel-polyfill/polyfill.min.js"><\/script>');
    </script>

    <script src="{{ dynamicAsset(path: 'public/assets/back-end/js/vendor-layout-init.js') }}"></script>
</body>

</html>

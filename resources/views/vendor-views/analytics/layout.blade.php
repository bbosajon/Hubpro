@extends('layouts.vendor.app')

@section('title-suffix', translate('Vendor Panel Report'))

@push('css_or_js')
    <link rel="stylesheet" href="{{ dynamicAsset(path: 'public/assets/back-end/css/admin/analytics.css') }}">
@endpush

@section('content')
    <div class="content container-fluid analytics-page">
        @include('admin-views.analytics.partials._header')
        @yield('analytics-body')
    </div>
    @isset($guide)
        @include('vendor-views.analytics.partials._view-guideline')
    @endisset
@endsection

@push('script')
    <script src="{{ dynamicAsset(path: 'public/assets/new/back-end/js/apexcharts.js') }}"></script>
    <script src="{{ dynamicAsset(path: 'public/assets/new/back-end/js/admin/analytics/analytics.js') }}"></script>
@endpush

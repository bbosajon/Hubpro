@extends('admin-views.analytics.layout')

@section('title', translate('Product Overview'))

@section('analytics-body')
    <div class="bo-products-page">
        @include('admin-views.analytics.products._portfolio')
        @include('admin-views.analytics.products._performance')
        @include('admin-views.analytics.products._inhouse')
        @include('admin-views.analytics.products._vendor')
        @include('admin-views.analytics.products._interest')
        @include('admin-views.analytics.products._details')
    </div>
@endsection

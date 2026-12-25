@extends('vendor-views.analytics.layout')

@section('title', translate('Tax Report'))

@section('analytics-body')
    <div class="bo-tax bo-vendor-tax">
        @include('vendor-views.analytics.tax._summary')
        @include('vendor-views.analytics.tax._modules')
        @include('vendor-views.analytics.tax._trend')
        @include('vendor-views.analytics.tax._category-type')
        @include('vendor-views.analytics.tax._returns')
        @include('vendor-views.analytics.tax._details')
    </div>
@endsection

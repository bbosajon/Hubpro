@extends('vendor-views.analytics.layout')

@section('title', translate('My Earnings'))

@section('analytics-body')
    <div class="bo-finance bo-vendor-earnings">
    @include('vendor-views.analytics.earnings._summary')
    @include('vendor-views.analytics.earnings._calculation')
    @include('vendor-views.analytics.earnings._splits')
    @include('vendor-views.analytics.earnings._trend')
    @include('vendor-views.analytics.earnings._details')
    </div>
@endsection

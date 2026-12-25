@extends('vendor-views.analytics.layout')

@section('title', translate('My Withdrawals'))

@section('analytics-body')
    <div class="bo-vendor-withdrawals">
    @include('vendor-views.analytics.withdrawals._wallet')
    @include('vendor-views.analytics.withdrawals._trend')
    @include('vendor-views.analytics.withdrawals._payable')
    @include('vendor-views.analytics.withdrawals._methods')
    @include('vendor-views.analytics.withdrawals._requests')
    </div>
@endsection

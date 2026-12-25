@extends('vendor-views.analytics.layout')

@section('title', translate('Order Overview'))

@section('analytics-body')
    <div class="bo-orders-page bo-vendor-orders">
        @include('vendor-views.analytics.orders._kpis')
        @include('admin-views.analytics.orders._trend')
        @include('vendor-views.analytics.orders._payment-delivery')
        @include('admin-views.analytics.orders._status')
        @include('vendor-views.analytics.orders._details')
    </div>
@endsection

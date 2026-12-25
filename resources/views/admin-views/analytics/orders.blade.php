@extends('admin-views.analytics.layout')

@section('title', translate('Order Overview'))

@section('analytics-body')
    <div class="bo-orders-page">
        @include('admin-views.analytics.orders._kpis')
        @include('admin-views.analytics.orders._trend')
        @include('admin-views.analytics.orders._performance')
        @include('admin-views.analytics.orders._status')
        @include('admin-views.analytics.orders._details')
    </div>
@endsection

@extends('vendor-views.analytics.layout')

@section('title', translate('Store Overview'))

@section('analytics-body')
    <div class="bo-vendor-overview">
        @include('vendor-views.analytics.store-overview._kpi-cards')
        @include('admin-views.analytics.business._attention-strip')
        @include('vendor-views.analytics.store-overview._trend')
        @include('vendor-views.analytics.store-overview._top-products')
        @include('admin-views.analytics.orders._status', ['statusBuckets' => $orderStatus['buckets']])
        @include('vendor-views.analytics.store-overview._promotions')
    </div>
@endsection

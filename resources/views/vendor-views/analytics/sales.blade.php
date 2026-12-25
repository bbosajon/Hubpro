@extends('vendor-views.analytics.layout')

@section('title', translate('Sales Overview'))

@section('analytics-body')
    <div class="bo-sales-page bo-vendor-sales">
        @include('vendor-views.analytics.sales._kpis')
        @include('admin-views.analytics.sales._trend')
        @include('vendor-views.analytics.sales._performance')
        <div class="bo-section-label mb-1">{{ translate('Product performance') }}</div>
        <div class="bo-section-caption">{{ translate('Your best-selling products this period, by item sales') }}</div>
        @include('vendor-views.analytics.store-overview._top-products')
        @include('vendor-views.analytics.sales._details')
    </div>
@endsection

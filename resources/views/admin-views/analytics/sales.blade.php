@extends('admin-views.analytics.layout')

@section('title', translate('Sales Overview'))

@section('analytics-body')
    <div class="bo-sales-page">
        @include('admin-views.analytics.sales._kpis')
        @include('admin-views.analytics.sales._trend')
        @include('admin-views.analytics.sales._rates')
        @include('admin-views.analytics.sales._performance')
        @include('admin-views.analytics.sales._products')
        @include('admin-views.analytics.sales._details')
    </div>
@endsection

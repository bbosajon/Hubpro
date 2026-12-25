@extends('vendor-views.analytics.layout')

@section('title', translate('Stock Health'))

@section('analytics-body')
    <div class="bo-stock-page bo-vendor-stock">
        @include('vendor-views.analytics.stock-health._snapshot')
        @include('vendor-views.analytics.stock-health._condition')
        @include('vendor-views.analytics.stock-health._details')
    </div>
@endsection

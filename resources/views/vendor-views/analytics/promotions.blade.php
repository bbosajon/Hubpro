@extends('vendor-views.analytics.layout')

@section('title', translate('My Promotions'))

@section('analytics-body')
    <div class="bo-vendor-promotions">
        @include('vendor-views.analytics.promotions._kpis')
        @include('vendor-views.analytics.promotions._coupons')
        @include('vendor-views.analytics.promotions._product-discounts')
        @include('vendor-views.analytics.promotions._deals')
        @if($campaigns !== null)
            @include('vendor-views.analytics.promotions._campaigns')
        @endif
    </div>
@endsection

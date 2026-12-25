@extends('vendor-views.analytics.layout')

@section('title', translate('Product Overview'))

@section('analytics-body')
    <div class="bo-products-page bo-vendor-products">
        @include('vendor-views.analytics.products._portfolio')
        @include('vendor-views.analytics.products._top-products')
        @unless($isAuctionReport)
            @include('vendor-views.analytics.products._ratings')
        @endunless
        @include('admin-views.analytics.products._interest')
        @include('vendor-views.analytics.products._categories')
        @include('vendor-views.analytics.products._details')
    </div>
@endsection

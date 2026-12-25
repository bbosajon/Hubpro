@php
    use Illuminate\Support\Facades\Session;
@endphp
@extends('layouts.vendor.app')
@include('layouts.vendor.partials.libs._offers-and-deals')

@section('title', translate('Clearance Sale'))

@section('content')
    @php($direction = Session::get('direction'))
    <div class="content container-fluid">
        <div class="d-flex justify-content-between align-items-center gap-3 mb-3">
            <h2 class="h1 mb-0 text-capitalize d-flex align-items-center gap-2">
                <img width="20" src="{{ dynamicAsset(path: 'public/assets/back-end/img/note.png') }}" alt="">
                {{ translate('Clearance Sale') }}
            </h2>
        </div>

        @include('vendor-views.promotion.clearance-sale.partials._clearance-sale-offer-setup')
        @include('vendor-views.promotion.clearance-sale.partials._product-add-list')
        @include('vendor-views.promotion.clearance-sale.partials._product-add-modal')
        @include('vendor-views.promotion.clearance-sale.partials._discount-update-modal')

        <span id="get-search-product-for-clearance-route" data-action="{{ route('vendor.retail.clearance-sale.search-product-for-clearance') }}"></span>
    </div>
@endsection

@push('script')
    <script src="{{ dynamicAsset(path: 'public/assets/back-end/js/vendor/clearance-sale.js') }}"></script>
    <script src="{{dynamicAsset(path: 'public/assets/back-end/js/search-and-select-multiple-product.js')}}"></script>
@endpush

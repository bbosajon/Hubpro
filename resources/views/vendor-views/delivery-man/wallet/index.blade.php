@extends('layouts.vendor.app')

@section('title',translate('Earning statement'))

@section('content')
    <div class="content container-fluid">
        <div class="mb-3">
            <h2 class="h1 mb-0 text-capitalize d-flex align-items-center gap-2">
                <img src="{{dynamicAsset(path: 'public/assets/back-end/img/add-new-seller.png')}}" alt="">
                {{translate('Earning statement')}}
            </h2>
        </div>
        @include('vendor-views.delivery-man.pages-inline-menu')
        @include('vendor-views.delivery-man.wallet._wallet-card')

        @include('vendor-views.delivery-man.wallet._account-cards')

        @include('vendor-views.delivery-man.wallet._withdraw-requests')
    </div>

@endsection

@push('script_2')
    <script src="{{ dynamicAsset(path: 'public/assets/back-end/js/vendor/withdraw.js') }}"></script>
@endpush

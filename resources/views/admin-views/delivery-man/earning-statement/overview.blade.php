@extends('layouts.admin.app')
@section('title', translate('Earning Statement'))

@push('css_or_js')
    <meta name="csrf-token" content="{{ csrf_token() }}">
@endpush

@section('content')
    <div class="content container-fluid">
        <div class="mb-4 pb-2">
            <h2 class="h1 mb-0 text-capitalize d-flex align-items-center gap-2">
                <img src="{{dynamicAsset(path: 'public/assets/back-end/img/add-new-seller.png')}}" alt="">
                {{translate('Earning statement')}}
            </h2>
        </div>
        @include('admin-views.delivery-man.pages-inline-menu')

        @include('admin-views.delivery-man.earning-statement._wallet-card')

        @include('admin-views.delivery-man.earning-statement._account-cards')

        @include('admin-views.delivery-man.earning-statement._withdraw-requests')
    </div>

@endsection

@push('script')
    <script src="{{ dynamicAsset(path: 'public/assets/back-end/js/admin/withdraw.js') }}"></script>
@endpush

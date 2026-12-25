@extends('vendor-views.analytics.layout')

@section('title', translate('Module performance'))

@section('analytics-body')
    <div class="bo-vendor-modules">
        @include('vendor-views.analytics.modules._cards')
        @if(count($cards))
            @include('vendor-views.analytics.modules._trend')
            @if(count($shares))
                @include('vendor-views.analytics.modules._shares')
            @endif
            @include('vendor-views.analytics.modules._comparison')
        @endif
    </div>
@endsection

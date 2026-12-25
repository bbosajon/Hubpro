@extends('admin-views.analytics.layout')

@section('title', translate('Business Overview'))

@section('analytics-body')
    @include('admin-views.analytics.business._kpi-cards')
    @include('admin-views.analytics.business._attention-strip')
    @include('admin-views.analytics.business._trend')
    @include('admin-views.analytics.business._marketplace-summary')
    <div class="row g-3">
        <div class="{{ $marketing === [] ? 'col-12' : 'col-lg-6' }} bo-summary-column">
            @include('admin-views.analytics.business._financial-summary')
        </div>
        @if($marketing !== [])
            <div class="col-lg-6 bo-summary-column">
                @include('admin-views.analytics.business._marketing-summary')
            </div>
        @endif
    </div>
@endsection

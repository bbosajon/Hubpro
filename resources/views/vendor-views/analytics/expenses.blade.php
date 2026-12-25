@extends('vendor-views.analytics.layout')

@section('title', translate('Expense report'))

@section('analytics-body')
    <div class="bo-finance bo-vendor-expenses">
    @include('vendor-views.analytics.expenses._summary')
    @include('vendor-views.analytics.expenses._calculation')
    @include('vendor-views.analytics.expenses._trend')
    @include('vendor-views.analytics.expenses._details')
    </div>
@endsection

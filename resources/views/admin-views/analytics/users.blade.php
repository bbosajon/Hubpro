@extends('admin-views.analytics.layout')

@section('title', translate('User Overview'))

@section('analytics-body')
    <div class="bo-users">
        @include('admin-views.analytics.users._base')
        @foreach($groups as $group)
            @include('admin-views.analytics.users._group', ['group' => $group])
        @endforeach
        @include('admin-views.analytics.users._growth')
    </div>
@endsection

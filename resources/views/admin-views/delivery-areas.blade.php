@extends('layouts.admin.app')

@section('title', 'Delivery areas')

@section('content')
<div class="content container-fluid">
    <h2 class="h3 mb-3">Delivery areas</h2>
    @if (session('delivery_message'))
        <div class="alert alert-success">{{ session('delivery_message') }}</div>
    @endif
    @if ($errors->any())
        <div class="alert alert-danger">{{ $errors->first() }}</div>
    @endif

    <form class="card mb-3" method="post" action="{{ route('admin.delivery-areas.save') }}">
        @csrf
        <input type="hidden" name="id" value="{{ old('id', $edit?->id) }}">
        <div class="card-body row g-3">
            @foreach (['region' => 'Region', 'name' => 'Area', 'instant_fee' => 'Instant fee (UGX)', 'pickup_fee' => 'Pickup fee (UGX)', 'door_fee' => 'Door fee (UGX)', 'pickup_days' => 'Pickup days', 'door_days' => 'Door days', 'pickup_station' => 'Pickup station and address'] as $field => $label)
                <div class="col-md-3">
                    <label class="form-label" for="{{ $field }}">{{ $label }}</label>
                    <input class="form-control" id="{{ $field }}" name="{{ $field }}"
                           type="{{ str_ends_with($field, '_fee') || str_ends_with($field, '_days') ? 'number' : 'text' }}" min="0"
                           value="{{ old($field, $edit->$field ?? (str_ends_with($field, '_days') ? 3 : '')) }}">
                </div>
            @endforeach
            <div class="col-12">
                <label><input type="checkbox" name="status" value="1" @checked($edit?->status ?? true)> Active</label>
                <div class="small text-muted">Leave a fee empty to hide that option in this area.</div>
            </div>
            <div class="col-12"><button class="btn btn-primary" type="submit">Save area</button></div>
        </div>
    </form>

    <div class="card table-responsive">
        <table class="table mb-0">
            <thead><tr><th>Region</th><th>Area</th><th>Instant</th><th>Pickup</th><th>Door</th><th>Active</th><th></th></tr></thead>
            <tbody>
            @foreach ($areas as $area)
                <tr>
                    <td>{{ $area->region }}</td><td>{{ $area->name }}</td>
                    <td>{{ $area->instant_fee ?? '-' }}</td><td>{{ $area->pickup_fee ?? '-' }}</td><td>{{ $area->door_fee ?? '-' }}</td>
                    <td>{{ $area->status ? 'Yes' : 'No' }}</td>
                    <td class="d-flex gap-2">
                        <a class="btn btn-outline-primary btn-sm" href="{{ route('admin.delivery-areas.index', ['edit' => $area->id]) }}">Edit</a>
                        <form method="post" action="{{ route('admin.delivery-areas.delete', $area->id) }}">
                            @csrf
                            <button class="btn btn-outline-danger btn-sm" type="submit">Delete</button>
                        </form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
</div>
@endsection

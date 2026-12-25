@extends('layouts.admin.app')

@section('title', translate('Stuck ledger posts'))

@section('content')
    <div class="content container-fluid">
        <div class="mb-3 mb-sm-20">
            <h2 class="h1 mb-1 text-capitalize d-flex align-items-center gap-2">
                <img width="20" src="{{ dynamicAsset(path: 'public/assets/back-end/img/order_report.png') }}" alt="">
                {{ translate('Stuck ledger posts') }}
            </h2>
            <p class="mb-0 text-body">{{ translate('Ledger journals that failed to post :count times or more. Fix the cause shown and the next retry posts them.', ['count' => $stuckAttempts]) }}</p>
        </div>

        <div class="card">
            <div class="px-3 py-4">
                <div class="min-w-300 min-w-100-mobile">
                    <form action="{{ route('admin.report.retail.transaction.ledger-outbox.index') }}" method="GET">
                        <div class="input-group">
                            <input type="search" name="searchValue" class="form-control" value="{{ $searchValue }}"
                                   placeholder="{{ translate('Search by source ID or event') }}">
                            <div class="input-group-append search-submit">
                                <button type="submit" aria-label="{{ translate('Search') }}"><i class="fi fi-rr-search"></i></button>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <div class="table-responsive">
                <table class="table table-hover table-borderless table-thead-bordered table-nowrap table-align-middle card-table">
                    <thead class="thead-light thead-50 text-capitalize">
                        <tr>
                            <th>{{ translate('Serial') }}</th>
                            <th>{{ translate('Date') }}</th>
                            <th>{{ translate('Ledger event') }}</th>
                            <th>{{ translate('Source') }}</th>
                            <th class="text-center">{{ translate('Failed attempts') }}</th>
                            <th>{{ translate('Next retry') }}</th>
                            <th>{{ translate('Reason') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($stuckEntries as $index => $stuckEntry)
                            <tr>
                                <td>{{ $stuckEntries->firstItem() + $index }}</td>
                                <td>{{ $stuckEntry->created_at?->format('d M Y, h:i A') }}</td>
                                <td>{{ $stuckEntry->event }}</td>
                                <td>#{{ $stuckEntry->source_id }}</td>
                                <td class="text-center">{{ $stuckEntry->attempts }}</td>
                                <td>{{ $stuckEntry->next_attempt_at?->format('d M Y, h:i A') }}</td>
                                <td class="text-wrap max-w-300"><span class="fs-12">{{ $stuckEntry->last_error }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if(count($stuckEntries) === 0)
                <div class="text-center p-4">
                    <img class="mb-3 w-160" src="{{ dynamicAsset(path: 'public/assets/new/back-end/img/empty-state-icon/default.png') }}" alt="{{ translate('No data found') }}">
                    <p class="mb-0">{{ translate('No data found') }}</p>
                </div>
            @else
                <div class="px-3 py-4 d-flex justify-content-end">{{ $stuckEntries->links() }}</div>
            @endif
        </div>
    </div>
@endsection

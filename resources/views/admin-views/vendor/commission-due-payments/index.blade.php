@extends('layouts.admin.app')

@section('title', translate('Vendor commission due payments'))

@section('content')
    <div class="content container-fluid">
        <div class="mb-3 mb-sm-20">
            <h2 class="h1 mb-0 text-capitalize">{{ translate('Vendor commission due payments') }}</h2>
        </div>

        <div class="position-relative nav--tab-wrapper mb-3 mb-sm-20">
            <ul class="nav nav-pills nav--tab" role="tablist">
                @foreach ($statusLabels as $tabStatus => $tabLabel)
                    <li class="nav-item">
                        <a class="nav-link d-inline-flex align-items-center gap-1 {{ $activeStatus === $tabStatus ? 'active' : '' }}"
                           href="{{ route('admin.people.vendors.commission-due-payments.index', ['status' => $tabStatus, 'searchValue' => request('searchValue')]) }}">
                            {{ $tabLabel }}
                            <span class="badge {{ $activeStatus === $tabStatus ? 'bg-white text-primary' : 'bg-light text-body' }} rounded-pill">{{ $statusCounts[$tabStatus] ?? 0 }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>

        <div class="card bs-border shadow-sm">
            <div class="card-body p-0">
                <div class="px-3 py-4">
                    <div class="min-w-300 min-w-100-mobile">
                        <form action="{{ route('admin.people.vendors.commission-due-payments.index') }}" method="get">
                            <input type="hidden" name="status" value="{{ $activeStatus }}">
                            <div class="input-group">
                                <input type="search" name="searchValue" class="form-control"
                                       placeholder="{{ translate('Search by payment ID, vendor ID or reference') }}"
                                       value="{{ request('searchValue') }}">
                                <div class="input-group-append search-submit">
                                    <button type="submit"><i class="fi fi-rr-search"></i></button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-hover table-borderless table-thead-bordered align-middle text-dark">
                        <thead class="text-capitalize">
                            <tr>
                                <th>{{ translate('Serial') }}</th>
                                <th>{{ translate('Vendor') }}</th>
                                <th>{{ translate('Submitted at') }}</th>
                                <th>{{ translate('Payment amount') }}</th>
                                <th>{{ translate('Payment method') }}</th>
                                <th>{{ translate('Payment information') }}</th>
                                <th class="text-center">{{ translate('Action') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($paymentRows as $key => $paymentRow)
                                <tr>
                                    <td>{{ $paymentRows->firstItem() + $key }}</td>
                                    <td>
                                        <a href="{{ route('admin.people.vendors.view', ['id' => $paymentRow['seller_id']]) }}" class="text-dark text-hover-primary">
                                            <div>{{ $paymentRow['seller_name'] }}</div>
                                            <div class="fs-12 text-body">{{ translate('ID') }}: #{{ $paymentRow['seller_id'] }}</div>
                                        </a>
                                    </td>
                                    <td>{{ $paymentRow['created_at']?->format('d M Y, h:i A') }}</td>
                                    <td>
                                        <div>{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $paymentRow['amount']), currencyCode: getCurrencyCode()) }}</div>
                                        @if ($paymentRow['is_auction'])
                                            <span class="badge badge-soft-info mt-1">{{ translate('Auction') }}</span>
                                            @if ($paymentRow['auction_product_id'] !== null)
                                                <div class="fs-12 text-body mt-1">{{ Str::limit($paymentRow['auction_name'], 30) }} (#{{ $paymentRow['auction_product_id'] }})</div>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="text-capitalize">{{ $paymentRow['payment_method'] }}</td>
                                    <td>
                                        @forelse (\Illuminate\Support\Arr::except($paymentRow['payment_info'], ['method_id']) as $infoKey => $infoValue)
                                            @if (! is_array($infoValue) && $infoValue !== null && $infoValue !== '')
                                                <div class="d-flex gap-1 lh-1 text-body fs-12 mb-1">
                                                    <span>{{ ucwords(str_replace('_', ' ', $infoKey)) }}:</span>
                                                    <span class="text-title">{{ $infoValue }}</span>
                                                </div>
                                            @endif
                                        @empty
                                            <span class="text-body fs-12">{{ $paymentRow['payment_reference'] ?? translate('N/a') }}</span>
                                        @endforelse
                                    </td>
                                    <td class="text-center">
                                        <div class="d-flex justify-content-center align-items-center gap-2">
                                            @if ($paymentRow['view_url'] !== null)
                                                <a href="{{ $paymentRow['view_url'] }}" class="btn btn-outline-info icon-btn" title="{{ translate('View') }}">
                                                    <i class="fi fi-sr-eye d-flex"></i>
                                                </a>
                                            @endif
                                            @if ($paymentRow['approve_url'] !== null)
                                                <form action="{{ $paymentRow['approve_url'] }}" method="post" id="approve-{{ $paymentRow['key'] }}">
                                                    @csrf
                                                    <button type="button" class="btn btn-outline-success icon-btn form-submit"
                                                            data-form-id="approve-{{ $paymentRow['key'] }}"
                                                            data-message="{{ translate('Want to approve this commission due payment').'?' }}"
                                                            title="{{ translate('Approve') }}">
                                                        <i class="fi fi-sr-check d-flex"></i>
                                                    </button>
                                                </form>
                                                <button type="button" class="btn btn-outline-danger icon-btn"
                                                        data-bs-toggle="modal" data-bs-target="#reject-{{ $paymentRow['key'] }}"
                                                        title="{{ translate('Reject') }}">
                                                    <i class="fi fi-rr-cross fs-12 d-flex"></i>
                                                </button>
                                            @else
                                                <span class="badge {{ $paymentRow['payment_status'] === \App\Services\New\VendorCommissionDuePaymentService::STATUS_PAID ? 'badge-soft-success' : 'badge-soft-danger' }}">
                                                    {{ $statusLabels[$paymentRow['payment_status']] ?? $paymentRow['payment_status'] }}
                                                </span>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if (count($paymentRows) === 0)
                    <div class="text-center p-4">
                        <img class="mb-3 w-160" src="{{ dynamicAsset(path: 'public/assets/new/back-end/img/empty-state-icon/default.png') }}" alt="{{ translate('No data found') }}">
                        <p class="mb-0">{{ translate('No data found') }}</p>
                    </div>
                @else
                    <div class="px-3 py-4 d-flex justify-content-end">{{ $paymentRows->links() }}</div>
                @endif
            </div>
        </div>
    </div>

    @foreach ($paymentRows as $paymentRow)
        @if ($paymentRow['reject_url'] !== null)
            @include('admin-views.vendor.commission-due-payments._reject-modal', [
                'rejectModalId' => 'reject-'.$paymentRow['key'],
                'rejectAction' => $paymentRow['reject_url'],
            ])
        @endif
    @endforeach
@endsection

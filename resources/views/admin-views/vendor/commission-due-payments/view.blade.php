@extends('layouts.admin.app')

@section('title', translate('Commission due payment details'))

@section('content')
    <div class="content container-fluid">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3 mb-sm-20">
            <h2 class="h1 mb-0 text-capitalize d-flex align-items-center gap-2">
                <a href="{{ route('admin.people.vendors.commission-due-payments.index', ['status' => $commissionDuePayment->payment_status]) }}" class="text-dark" title="{{ translate('Back') }}">
                    <i class="fi fi-rr-arrow-left d-flex"></i>
                </a>
                {{ translate('Commission due payment details') }}
            </h2>
            @if ($isPending)
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-danger" data-bs-toggle="modal" data-bs-target="#rejectCommissionDueModal-{{ $commissionDuePayment->id }}">
                        {{ translate('Reject') }}
                    </button>
                    <form action="{{ route('admin.people.vendors.commission-due-payments.approve', ['id' => $commissionDuePayment->id]) }}" method="post" id="approve-commission-due-{{ $commissionDuePayment->id }}">
                        @csrf
                        <button type="button" class="btn btn-primary form-submit"
                                data-form-id="approve-commission-due-{{ $commissionDuePayment->id }}"
                                data-message="{{ translate('Want to approve this commission due payment').'?' }}">
                            {{ translate('Approve') }}
                        </button>
                    </form>
                </div>
            @endif
        </div>

        <div class="row g-3">
            <div class="col-lg-8">
                <div class="card h-100">
                    <div class="card-header">
                        <h3 class="mb-0 d-flex align-items-center gap-2">
                            {{ translate('Payment') }} #{{ $commissionDuePayment->id }}
                            <span class="badge {{ $statusBadgeClass }}">{{ $statusLabels[$commissionDuePayment->payment_status] ?? $commissionDuePayment->payment_status }}</span>
                        </h3>
                    </div>
                    <div class="card-body">
                        <div class="bg-light rounded d-flex justify-content-between align-items-center gap-2 p-3 mb-3">
                            <span class="text-body">{{ translate('Payment amount') }}</span>
                            <span class="fs-18 fw-bold text-dark">{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $commissionDuePayment->amount), currencyCode: getCurrencyCode()) }}</span>
                        </div>

                        <div class="table-responsive">
                            <table class="table table-borderless mb-0 text-dark">
                                <tbody>
                                    @if ($commissionDuePayment->credited_amount > 0)
                                        <tr>
                                            <td class="text-body">{{ translate('Added to withdrawable balance') }}</td>
                                            <td class="text-end">{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $commissionDuePayment->credited_amount), currencyCode: getCurrencyCode()) }}</td>
                                        </tr>
                                    @endif
                                    <tr>
                                        <td class="text-body">{{ translate('Payment method') }}</td>
                                        <td class="text-end text-capitalize">{{ $paymentMethodLabels[$commissionDuePayment->payment_method] ?? str_replace('_', ' ', $commissionDuePayment->payment_method) }}</td>
                                    </tr>
                                    @if (filled($commissionDuePayment->payment_info['method_name'] ?? null))
                                        <tr>
                                            <td class="text-body">{{ translate('Offline method') }}</td>
                                            <td class="text-end">{{ $commissionDuePayment->payment_info['method_name'] }}</td>
                                        </tr>
                                    @endif
                                    <tr>
                                        <td class="text-body">{{ translate('Reference') }}</td>
                                        <td class="text-end">{{ $commissionDuePayment->reference ?? translate('N/a') }}</td>
                                    </tr>
                                    <tr>
                                        <td class="text-body">{{ translate('Submitted at') }}</td>
                                        <td class="text-end">{{ $commissionDuePayment->created_at?->format('d M Y, h:i A') }}</td>
                                    </tr>
                                    <tr>
                                        <td class="text-body">{{ translate('Paid at') }}</td>
                                        <td class="text-end">{{ $commissionDuePayment->paid_at?->format('d M Y, h:i A') ?? translate('N/a') }}</td>
                                    </tr>
                                    @if ($commissionDuePayment->reviewer)
                                        <tr>
                                            <td class="text-body">{{ translate('Reviewed by') }}</td>
                                            <td class="text-end">{{ $commissionDuePayment->reviewer->name }}</td>
                                        </tr>
                                    @endif
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-lg-4">
                <div class="card mb-3">
                    <div class="card-header">
                        <h3 class="mb-0">{{ translate('Vendor information') }}</h3>
                    </div>
                    <div class="card-body">
                        @if ($commissionDuePayment->seller)
                            <a href="{{ route('admin.people.vendors.view', ['id' => $commissionDuePayment->seller_id]) }}" class="d-block fw-semibold text-dark text-hover-primary mb-2">
                                {{ $commissionDuePayment->seller->shop?->name ?? $commissionDuePayment->seller->f_name }}
                            </a>
                            <div class="d-flex flex-column gap-1 fs-12 text-body">
                                <span>{{ translate('Name') }}: <span class="text-dark">{{ trim($commissionDuePayment->seller->f_name.' '.$commissionDuePayment->seller->l_name) }}</span></span>
                                <span>{{ translate('Phone') }}: <span class="text-dark">{{ $commissionDuePayment->seller->phone }}</span></span>
                                <span>{{ translate('Email') }}: <span class="text-dark">{{ $commissionDuePayment->seller->email }}</span></span>
                            </div>
                        @else
                            <span class="text-body">{{ translate('Vendor not found') }}</span>
                        @endif
                    </div>
                </div>

                @if ($paymentInformation !== [] || filled($commissionDuePayment->payment_info['payment_note'] ?? null))
                    <div class="card mb-3">
                        <div class="card-header">
                            <h3 class="mb-0">{{ translate('Payment information') }}</h3>
                        </div>
                        <div class="card-body d-flex flex-column gap-2 fs-12">
                            @foreach ($paymentInformation as $infoKey => $infoValue)
                                <div class="d-flex justify-content-between gap-2">
                                    <span class="text-body">{{ ucwords(str_replace('_', ' ', $infoKey)) }}</span>
                                    <span class="text-dark text-end">{{ $infoValue }}</span>
                                </div>
                            @endforeach
                            @if (filled($commissionDuePayment->payment_info['payment_note'] ?? null))
                                <div>
                                    <div class="text-body mb-1">{{ translate('Payment note') }}</div>
                                    <div class="text-dark">{{ $commissionDuePayment->payment_info['payment_note'] }}</div>
                                </div>
                            @endif
                        </div>
                    </div>
                @endif

                @if (filled($commissionDuePayment->payment_info['rejection_note'] ?? null))
                    <div class="card">
                        <div class="card-header">
                            <h3 class="mb-0">{{ translate('Rejection note') }}</h3>
                        </div>
                        <div class="card-body fs-12 text-dark">{{ $commissionDuePayment->payment_info['rejection_note'] }}</div>
                    </div>
                @endif
            </div>
        </div>
    </div>

    @if ($isPending)
        @include('admin-views.vendor.commission-due-payments._reject-modal', [
            'rejectModalId' => 'rejectCommissionDueModal-'.$commissionDuePayment->id,
            'rejectAction' => route('admin.people.vendors.commission-due-payments.reject', ['id' => $commissionDuePayment->id]),
        ])
    @endif
@endsection

@extends('layouts.admin.app')

@use('App\Services\New\PaymentRequestService')

@section('title', translate('Unapplied gateway payments'))

@section('content')
    <div class="content container-fluid">
        <div class="mb-3 mb-sm-20">
            <h2 class="h1 mb-1 text-capitalize d-flex align-items-center gap-2">
                <img width="20" src="{{ dynamicAsset(path: 'public/assets/back-end/img/order_report.png') }}" alt="">
                {{ translate('Unapplied gateway payments') }}
            </h2>
            <p class="mb-0 text-body">{{ translate('Gateway payments that were captured but could not be applied. Refund each one to the payer outside the system, then mark it refunded here.') }}</p>
        </div>

        <div class="inline-page-menu my-4">
            <ul class="nav nav-pills nav--tab gap-3">
                @foreach($refundStatusLabels as $statusKey => $statusLabel)
                    <li class="nav-item">
                        <a class="nav-link {{ $refundStatus === $statusKey ? 'active' : '' }}"
                           href="{{ route('admin.report.retail.transaction.unapplied-payments.index', [PaymentRequestService::FILTER_REFUND_STATUS => $statusKey]) }}">
                            {{ $statusLabel }}
                            <span class="badge badge-soft-{{ $statusKey === PaymentRequestService::REFUND_STATUS_AWAITING ? 'danger' : 'success' }} ms-1">{{ number_format($refundStatusCounts[$statusKey] ?? 0) }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </div>

        <div class="card">
            <div class="px-3 py-4">
                <div class="min-w-300 min-w-100-mobile">
                    <form action="{{ route('admin.report.retail.transaction.unapplied-payments.index') }}" method="GET">
                        <input type="hidden" name="{{ PaymentRequestService::FILTER_REFUND_STATUS }}" value="{{ $refundStatus }}">
                        <div class="input-group">
                            <input type="search" name="searchValue" class="form-control" value="{{ $searchValue }}"
                                   placeholder="{{ translate('Search by payment request ID or transaction ID') }}">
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
                            <th>{{ translate('Payment request ID') }}</th>
                            <th>{{ translate('Gateway') }}</th>
                            <th>{{ translate('Transaction ID') }}</th>
                            <th class="text-end">{{ translate('Amount') }}</th>
                            <th>{{ translate('Payer') }}</th>
                            <th>{{ translate('Payment for') }}</th>
                            <th>{{ translate('Reason') }}</th>
                            <th>{{ translate('Refund status') }}</th>
                            @if($isAwaitingRefund)
                                <th class="text-center">{{ translate('Action') }}</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($unappliedPayments as $index => $unappliedPayment)
                            @php($isSellerPayer = $unappliedPayment->payerType() === PaymentRequestService::PAYER_TYPE_SELLER)
                            <tr>
                                <td>{{ $unappliedPayments->firstItem() + $index }}</td>
                                <td>{{ $unappliedPayment->created_at?->format('d M Y, h:i A') }}</td>
                                <td><span class="fs-12">{{ $unappliedPayment->id }}</span></td>
                                <td>{{ ucwords(str_replace('_', ' ', (string) $unappliedPayment->payment_method)) }}</td>
                                <td>{{ $unappliedPayment->transaction_id ?? '-' }}</td>
                                <td class="text-end fw-bold">{{ number_format((float) $unappliedPayment->payment_amount, $amountDecimals) }} {{ $unappliedPayment->currency_code }}</td>
                                <td>
                                    <div>{{ $unappliedPayment->payerName() ?? translate('Unknown') }}</div>
                                    @if($unappliedPayment->payer_id)
                                        <a class="fs-12 text-body hover-c1" target="_blank"
                                           href="{{ $isSellerPayer ? route('admin.people.vendors.view', ['id' => $unappliedPayment->payer_id]) : route('admin.people.customer.view', ['user_id' => $unappliedPayment->payer_id]) }}">
                                            {{ $isSellerPayer ? translate('Vendor') : translate('Customer') }} #{{ $unappliedPayment->payer_id }}
                                        </a>
                                    @endif
                                </td>
                                <td>{{ $paymentPurposeLabels[$unappliedPayment->success_hook] ?? $unappliedPayment->success_hook }}</td>
                                <td>{{ $unappliedReasonLabels[$unappliedPayment->unapplied_reason] ?? $unappliedPayment->unapplied_reason }}</td>
                                <td>
                                    @if($unappliedPayment->unapplied_refunded_at)
                                        <span class="badge badge-soft-success">{{ translate('Refunded') }}</span>
                                        <div class="fs-12 text-body mt-1">{{ translate('Refunded at') }}: {{ $unappliedPayment->unapplied_refunded_at->format('d M Y, h:i A') }}</div>
                                        <div class="fs-12 text-body">{{ translate('Refunded by') }}: {{ $unappliedPayment->unappliedRefundedBy?->name ?? translate('Unknown') }}</div>
                                        <div class="fs-12 text-body">{{ translate('Refund reference') }}: {{ $unappliedPayment->unapplied_refund_reference }}</div>
                                    @else
                                        <span class="badge badge-soft-danger">{{ translate('Awaiting refund') }}</span>
                                    @endif
                                </td>
                                @if($isAwaitingRefund)
                                    <td class="text-center">
                                        <button type="button" class="btn btn-outline-success btn-sm"
                                                data-bs-toggle="modal" data-bs-target="#markRefundedModal-{{ $unappliedPayment->id }}">
                                            {{ translate('Mark refunded') }}
                                        </button>
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if(count($unappliedPayments) === 0)
                <div class="text-center p-4">
                    <img class="mb-3 w-160" src="{{ dynamicAsset(path: 'public/assets/new/back-end/img/empty-state-icon/default.png') }}" alt="{{ translate('No data found') }}">
                    <p class="mb-0">{{ translate('No data found') }}</p>
                </div>
            @else
                <div class="px-3 py-4 d-flex justify-content-end">{{ $unappliedPayments->links() }}</div>
            @endif
        </div>
    </div>

    @if($isAwaitingRefund)
        @foreach($unappliedPayments as $unappliedPayment)
            <div class="modal fade" id="markRefundedModal-{{ $unappliedPayment->id }}" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <div class="modal-content">
                        <form action="{{ route('admin.report.retail.transaction.unapplied-payments.mark-refunded') }}" method="POST">
                            @csrf
                            <div class="modal-body">
                                <input type="hidden" name="id" value="{{ $unappliedPayment->id }}">
                                <h4 class="mb-2">{{ translate('Mark payment as refunded') }}</h4>
                                <p class="mb-3 text-body">{{ translate('Confirm only after the money has been returned to the payer outside the system') }}</p>
                                <label class="form-label" for="refund-reference-{{ $unappliedPayment->id }}">{{ translate('Refund reference') }}</label>
                                <input type="text" class="form-control" id="refund-reference-{{ $unappliedPayment->id }}" name="refund_reference" maxlength="191" required
                                       placeholder="{{ translate('Bank or gateway refund reference') }}">
                                <div class="d-flex flex-wrap justify-content-end gap-3 mt-3">
                                    <button type="button" class="btn btn-secondary px-3" data-bs-dismiss="modal">{{ translate('Close') }}</button>
                                    <button type="submit" class="btn btn-primary">{{ translate('Mark refunded') }}</button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        @endforeach
    @endif
@endsection

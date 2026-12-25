@extends('layouts.admin.app')
@section('title', translate('Collect Cash'))

@push('css_or_js')
    <link rel="stylesheet" href="{{ dynamicAsset(path: 'public/assets/back-end/css/delivery-man-cash-collect.css') }}">
@endpush

@section('content')
    @php
        $money = fn (float $usd): string => setCurrencySymbol(amount: usdToDefaultCurrency(amount: $usd), currencyCode: getCurrencyCode(type: 'default'));
    @endphp
    <div class="content container-fluid">
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-3">
            <h2 class="h1 mb-0 text-capitalize d-flex align-items-center gap-2">
                <img src="{{ dynamicAsset(path: 'public/assets/back-end/img/earning_statictics.png') }}" alt="">
                {{ translate('Collect Cash') }}
            </h2>
            <a href="{{ route('admin.people.delivery-man.earning-statement-overview', ['id' => $deliveryMan['id']]) }}" class="btn btn-sm btn-outline-primary d-flex align-items-center gap-1">
                <i class="fi fi-rr-arrow-small-left"></i>
                {{ translate('Back') }}
            </a>
        </div>

        <div class="row g-3">
            <div class="col-12">
                <div class="card">
                    <div class="card-header">
                        <h4 class="mb-0 d-flex align-items-center gap-2">
                            <i class="fi fi-sr-money text-primary"></i>
                            {{ translate('Collect Cash') }}
                        </h4>
                    </div>
                    <form action="{{ route('admin.people.delivery-man.cash-receive', ['id' => $deliveryMan['id']]) }}" method="post">
                        @csrf
                        <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                        <div class="card-body d-flex flex-column gap-3">
                            <div class="d-flex align-items-center gap-3 p-3 bg-section rounded-10">
                                <img class="avatar rounded-circle object-fit-cover flex-shrink-0" width="48" height="48" alt=""
                                     src="{{ getStorageImages(path: $deliveryMan->image_full_url, type: 'backend-profile') }}">
                                <div class="d-flex flex-column min-w-0">
                                    <h4 class="mb-0 text-break">{{ $deliveryMan['f_name'] }} {{ $deliveryMan['l_name'] }}</h4>
                                    <span class="fs-12 text-muted">{{ $deliveryMan['country_code'].$deliveryMan['phone'] }}</span>
                                </div>
                            </div>

                            <div class="cash-collect-figures">
                                <div class="cash-collect-figure">
                                    <span class="cash-collect-figure__label">{{ translate('Cash in hand') }}</span>
                                    <span class="cash-collect-figure__value">{{ $money($balances['cash_in_hand']) }}</span>
                                </div>
                                <div class="cash-collect-figure">
                                    <span class="cash-collect-figure__label d-flex align-items-center gap-1">
                                        {{ translate('Adjusted with earnings') }}
                                        <i class="fi fi-sr-info cash-collect-figure__info" tabindex="0" role="button" aria-label="{{ translate('How adjusted with earnings works') }}"
                                           data-bs-toggle="tooltip" data-bs-placement="top" data-bs-title="{{ translate('Covered by the deliveryman’s earnings. Settled automatically when the full collectable cash is received.') }}"></i>
                                    </span>
                                    <span class="cash-collect-figure__value text-danger">{{ $money($balances['adjustable_amount']) }}</span>
                                </div>
                                <div class="cash-collect-figure cash-collect-figure--highlight">
                                    <span class="cash-collect-figure__label">{{ translate('Collectable cash') }}</span>
                                    <span class="cash-collect-figure__value text-primary">{{ $money($balances['collectable_cash']) }}</span>
                                </div>
                            </div>

                            <div>
                                <label class="form-label fw-semibold" for="cash-collect-amount">{{ translate('Amount to receive') }}</label>
                                <div class="d-flex flex-column flex-sm-row align-items-sm-start gap-2">
                                    <div class="flex-grow-1">
                                        <div class="cash-collect-amount">
                                            <span class="cash-collect-amount__symbol">{{ getCurrencySymbol(currencyCode: getCurrencyCode(type: 'default')) }}</span>
                                            <input type="number" name="amount" id="cash-collect-amount" class="form-control cash-collect-amount__input" min="0.01" max="{{ usdToDefaultCurrency(amount: $balances['collectable_cash']) }}" step="any"
                                                   placeholder="{{ translate('Enter amount') }}" value="{{ old('amount') }}" required>
                                        </div>
                                        <span class="d-block fs-12 text-muted mt-1">{{ translate('You can receive up to :amount', ['amount' => $money($balances['collectable_cash'])]) }}</span>
                                    </div>
                                    <button type="submit" class="btn btn-primary cash-collect-submit px-4" @disabled($balances['collectable_cash'] <= 0)>{{ translate('Receive') }}</button>
                                </div>
                                @foreach ($errors->all() as $error)
                                    <span class="d-block text-danger fs-12 mt-1">{{ $error }}</span>
                                @endforeach
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <div class="col-12">
                <div class="card">
                    <div class="card-header">
                        <div class="d-flex flex-column gap-1">
                            <h4 class="mb-0 d-flex align-items-center gap-2">
                                <i class="fi fi-rr-time-past text-primary"></i>
                                {{ translate('Collection history') }}
                                <span class="badge badge-soft-info">{{ $transactions->total() }}</span>
                            </h4>
                            <span class="fs-12 text-muted">{{ translate('Cash received from this deliveryman, newest first') }}</span>
                        </div>
                    </div>
                    <div class="card-body p-0">
                        @include('admin-views.delivery-man.earning-statement._collection-history-table')
                    </div>
                    @if ($transactions->hasPages())
                        <div class="card-footer d-flex justify-content-center justify-content-md-end">
                            {!! $transactions->links() !!}
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
@endsection


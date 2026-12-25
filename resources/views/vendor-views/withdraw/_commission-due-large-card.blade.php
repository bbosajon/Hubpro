<div class="card h-100 shadow-none border bg-light">
    <div class="card-body d-flex flex-column gap-10 align-items-center justify-content-center text-center">
        <img width="48" class="mb-2" src="{{ dynamicAsset(path: 'public/assets/back-end/img/tcg.png') }}" alt="">
        <h3 class="mb-0 fz-24 text-danger">
            {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $walletSummary['commissionDue']), currencyCode: getCurrencyCode(type: 'default')) }}
        </h3>
        <div class="font-weight-bold text-capitalize">{{ translate('Total Commission Due') }}</div>
        <p class="fs-12 text-muted mb-3">
            {{ translate('Commission you owe the admin') }}
        </p>
        @if ($walletSummary['canPayCommissionDueFromBalance'])
            @if ($walletSummary['isCommissionDuePaymentInReview'])
                <span class="badge badge-soft-warning">{{ translate('Pending approval') }}</span>
                <span class="w-100" data-toggle="tooltip" title="{{ translate('An offline commission payment is waiting for admin approval') }}">
                    <button type="button" class="btn btn--primary px-4 w-100" disabled>
                        {{ translate('Wallet Adjustment') }}
                    </button>
                </span>
            @else
                <form class="w-100" action="{{ route('vendor.business-settings.withdraw.pay-commission-due') }}" method="POST">
                    @csrf
                    <input type="hidden" name="payment_method" value="{{ \App\Services\New\VendorCommissionDuePaymentService::METHOD_WALLET }}">
                    <button type="submit" class="btn btn--primary px-4 w-100">
                        {{ translate('Wallet Adjustment') }}
                    </button>
                </form>
                <p class="fs-12 text-muted mb-0">
                    {{ translate('Balance after adjustment') }}: {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $walletSummary['balanceAfterAdjustment']), currencyCode: getCurrencyCode(type: 'default')) }}
                </p>
            @endif
        @elseif ($walletSummary['isCommissionDuePaymentInReview'])
            <span class="badge badge-soft-warning">{{ translate('Pending approval') }}</span>
        @elseif ($walletSummary['canPayCommissionDue'])
            <button type="button" class="btn btn--primary px-4 w-100" data-toggle="modal" data-target="#pay-commission-due-modal">
                {{ translate('Pay Commission Due') }}
            </button>
        @endif
    </div>
</div>

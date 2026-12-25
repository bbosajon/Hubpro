<div class="card h-100 shadow-none border bg-light">
    <div class="card-body d-flex flex-column gap-10 align-items-center justify-content-center text-center">
        <img width="48" class="mb-2" src="{{ dynamicAsset(path: 'public/assets/back-end/img/withdraw.png') }}" alt="">
        <h3 class="mb-0 fz-24 text-primary">
            {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $walletSummary['withdrawableBalance']), currencyCode: getCurrencyCode(type: 'default')) }}
        </h3>
        <div class="font-weight-bold text-capitalize">{{ translate('Withdrawable balance') }}</div>
        <p class="fs-12 text-muted mb-3">
            {{ translate('Ready to request as a withdrawal') }}
        </p>
        @include('vendor-views.withdraw._withdraw-action')
    </div>
</div>

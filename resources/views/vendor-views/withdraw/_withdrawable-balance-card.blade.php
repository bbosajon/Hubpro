<div class="col-sm-6 col-lg-4">
    <div class="card card-body h-100 justify-content-center shadow-none border">
        <div class="d-flex gap-2 justify-content-between align-items-center">
            <div class="d-flex flex-column align-items-start">
                <h3 class="mb-1 fz-20 text-primary">
                    {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $walletSummary['withdrawableBalance']), currencyCode: getCurrencyCode(type: 'default')) }}
                </h3>
                <div class="text-capitalize fs-12 mb-0">{{ translate('Withdrawable balance') }}</div>
            </div>
            <img width="36" src="{{ dynamicAsset(path: 'public/assets/back-end/img/withdraw.png') }}" alt="">
        </div>
        @if (! $walletSummary['canPayCommissionDueFromBalance'] && in_array($walletSummary['withdrawAction'], [\App\Services\New\VendorWalletService::ACTION_WITHDRAW, \App\Services\New\VendorWalletService::ACTION_WALLET_ADJUSTMENT], true))
            <div class="mt-2">
                @include('vendor-views.withdraw._withdraw-action', ['buttonClass' => 'btn-sm'])
            </div>
        @endif
    </div>
</div>

@if ($walletSummary['withdrawAction'] === \App\Services\New\VendorWalletService::ACTION_PAY_DUE)
    <span class="w-100" data-toggle="tooltip" title="{{ translate('Pay the commission due before you withdraw') }}">
        <button type="button" class="btn btn--primary {{ $buttonClass ?? 'px-4' }} w-100" disabled>
            {{ translate('Withdraw') }}
        </button>
    </span>
@elseif ($walletSummary['withdrawAction'] === \App\Services\New\VendorWalletService::ACTION_WALLET_ADJUSTMENT)
    <div class="w-100 border rounded bg-white p-3 text-left">
        <div class="d-flex justify-content-between align-items-center mb-1">
            <span class="fs-12 font-weight-bold text-dark">{{ translate('Auction balance') }}</span>
            <span class="font-weight-bold text-dark">{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $walletSummary['auctionBalance']), currencyCode: getCurrencyCode(type: 'default')) }}</span>
        </div>
        <p class="fs-12 text-muted mb-2">{{ translate('Delivered auction earnings. Wallet Adjustment pays the commission due and adds the rest to your withdrawable balance.') }}</p>
        <button type="button" class="btn btn--primary {{ $buttonClass ?? 'px-4' }} w-100" data-toggle="modal" data-target="#auction-wallet-adjustment-modal">
            {{ translate('Wallet Adjustment') }}
        </button>
    </div>
@elseif ($walletSummary['withdrawAction'] === \App\Services\New\VendorWalletService::ACTION_WITHDRAW)
    <button type="button" class="btn btn--primary {{ $buttonClass ?? 'px-4' }} w-100" data-toggle="offcanvas" data-target=".withdraw-request-offcanvas">
        {{ translate('Withdraw') }}
    </button>
@else
    <span class="w-100" data-toggle="tooltip" title="{{ translate('Due to no balance this button is disabled') }}">
        <button type="button" class="btn btn--primary {{ $buttonClass ?? 'px-4' }} w-100" disabled>
            {{ translate('Withdraw') }}
        </button>
    </span>
@endif

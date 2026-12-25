<div class="card mb-3">
    <div class="card-header">
        <h4 class="d-flex align-items-center text-capitalize gap-10 mb-0">
            <img width="20" class="mb-1" src="{{ dynamicAsset(path: 'public/assets/back-end/img/admin-wallet.png') }}" alt="">
            {{ translate('Deliveryman Wallet') }}
        </h4>
    </div>
    <div class="card-body">
        <div class="row g-2" id="order_stats">
            <div class="col-xl-4">
                <div class="card h-100 shadow-none border bg-light">
                    <div class="card-body d-flex flex-column gap-10 align-items-center justify-content-center text-center">
                        <img width="48" class="mb-2" src="{{ dynamicAsset(path: 'public/assets/back-end/img/cc.png') }}" alt="">
                        <h3 class="mb-0 fz-24 text-primary">
                            {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $balances['collectable_cash']), currencyCode: getCurrencyCode()) }}
                        </h3>
                        <div class="font-weight-bold text-capitalize">{{ translate('Collectable cash') }}</div>
                        <p class="fs-12 text-muted mb-0">
                            {{ translate('Amount you can receive now') }}
                        </p>
                        <a href="{{ route('vendor.delivery-man.wallet.cash-collect', ['id' => $deliveryMan->id]) }}" class="btn btn--primary w-100 text-capitalize">{{ translate('Collect Cash') }}</a>
                    </div>
                </div>
            </div>
            <div class="col-xl-8">
                <div class="row g-2 h-100">
                    @include('vendor-views.delivery-man.wallet._wallet-stat-card', ['amount' => $balances['cash_in_hand'], 'label' => translate('Cash in hand'), 'icon' => 'cash-in-hand.png'])
                    @include('vendor-views.delivery-man.wallet._wallet-stat-card', ['amount' => $balances['current_balance'], 'label' => translate('Current Balance'), 'icon' => 'withdraw-icon.png'])
                    @include('vendor-views.delivery-man.wallet._wallet-stat-card', ['amount' => $balances['withdrawable_balance'], 'label' => translate('Withdrawable balance'), 'icon' => 'withdraw.png', 'amountClass' => 'text-primary'])
                    @include('vendor-views.delivery-man.wallet._wallet-stat-card', ['amount' => $balances['pending_withdraw'], 'label' => translate('Pending Withdraw'), 'icon' => 'pw.png', 'amountClass' => 'text-warning'])
                    @include('vendor-views.delivery-man.wallet._wallet-stat-card', ['amount' => $balances['total_withdraw'], 'label' => translate('Total withdrawn'), 'icon' => 'aw.png', 'amountClass' => 'text-success'])
                    @include('vendor-views.delivery-man.wallet._wallet-stat-card', ['amount' => $balances['total_earn'], 'label' => translate('Total earned'), 'icon' => 'tdce.png'])
                </div>
            </div>
        </div>
    </div>
</div>

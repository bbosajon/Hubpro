<div class="card mb-3">
    <div class="card-header">
        <h3 class="d-flex align-items-center text-capitalize gap-2 mb-0">
            <img width="20" class="mb-1" src="{{ dynamicAsset(path: 'public/assets/back-end/img/admin-wallet.png') }}" alt="">
            {{ translate('Deliveryman Wallet') }}
        </h3>
    </div>
    <div class="card-body">
        <div class="row g-2" id="order_stats">
            <div class="col-xl-4">
                <div class="card h-100 shadow-none border bg-light">
                    <div class="card-body d-flex flex-column gap-2 align-items-center justify-content-center text-center">
                        <img width="48" class="mb-2" src="{{ dynamicAsset(path: 'public/assets/back-end/img/cc.png') }}" alt="">
                        <h3 class="mb-0 h1 text-primary">
                            {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $balances['collectable_cash']), currencyCode: getCurrencyCode()) }}
                        </h3>
                        <div class="fw-bold text-capitalize">{{ translate('Collectable cash') }}</div>
                        <p class="fs-12 text-muted mb-0">
                            {{ translate('Amount you can receive now') }}
                        </p>
                        <a href="{{ route('admin.people.delivery-man.collect-cash', ['id' => $deliveryMan->id]) }}" class="btn btn-primary w-100">{{ translate('Collect Cash') }}</a>
                    </div>
                </div>
            </div>
            <div class="col-xl-8">
                <div class="row g-2 h-100">
                    @include('admin-views.delivery-man.earning-statement._wallet-stat-card', ['amount' => $balances['cash_in_hand'], 'label' => translate('Cash in hand'), 'icon' => 'cash-in-hand.png'])
                    @include('admin-views.delivery-man.earning-statement._wallet-stat-card', ['amount' => $balances['current_balance'], 'label' => translate('Current balance'), 'icon' => 'withdraw-icon.png'])
                    @include('admin-views.delivery-man.earning-statement._wallet-stat-card', ['amount' => $balances['withdrawable_balance'], 'label' => translate('Withdrawable balance'), 'icon' => 'withdraw.png', 'amountClass' => 'text-primary'])
                    @include('admin-views.delivery-man.earning-statement._wallet-stat-card', ['amount' => $balances['pending_withdraw'], 'label' => translate('Pending withdraw'), 'icon' => 'pw.png', 'amountClass' => 'text-warning'])
                    @include('admin-views.delivery-man.earning-statement._wallet-stat-card', ['amount' => $balances['total_withdraw'], 'label' => translate('Total withdrawn'), 'icon' => 'aw.png', 'amountClass' => 'text-success'])
                    @include('admin-views.delivery-man.earning-statement._wallet-stat-card', ['amount' => $balances['total_earn'], 'label' => translate('Total earned'), 'icon' => 'tdce.png'])
                </div>
            </div>
        </div>
    </div>
</div>

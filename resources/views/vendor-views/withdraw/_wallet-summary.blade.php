<div class="card mb-3">
    <div class="card-header flex-wrap gap-2">
        <h4 class="d-flex align-items-center gap-10 mb-0 text-capitalize">
            <img width="20" src="{{ dynamicAsset(path: 'public/assets/back-end/img/admin-wallet.png') }}" alt="">
            {{ translate('Vendor Wallet') }}
            <span class="fs-12 fw-normal text-muted">{{ translate('All time · POS not included') }}</span>
        </h4>
        <div class="d-flex flex-wrap align-items-center gap-2">
            @foreach ($walletBusinessModules as $walletBusinessModule)
                <span class="badge badge-soft-primary">{{ $walletBusinessModule }}</span>
            @endforeach
        </div>
    </div>
    <div class="card-body">
        <div class="row g-2">
            <div class="col-xl-4">
                @if ($walletSummary['hasCommissionDue'])
                    @include('vendor-views.withdraw._commission-due-large-card')
                @else
                    @include('vendor-views.withdraw._withdrawable-balance-large-card')
                @endif
            </div>
            <div class="col-xl-8">
                <div class="row g-1 h-100">
                    @include('vendor-views.withdraw._wallet-stat-card', ['amount' => $walletSummary['pendingWithdraw'], 'label' => translate('Pending Withdraw'), 'icon' => 'pw.png', 'amountClass' => 'text-warning'])
                    @include('vendor-views.withdraw._wallet-stat-card', ['amount' => $walletSummary['withdrawn'], 'label' => translate('Already Withdrawn'), 'icon' => 'aw.png', 'amountClass' => 'text-success'])
                    @include('vendor-views.withdraw._wallet-stat-card', ['amount' => $walletSummary['collectedCash'], 'label' => translate('Collected cash'), 'icon' => 'cc.png'])
                    @include('vendor-views.withdraw._wallet-stat-card', ['amount' => $walletSummary['commissionTotal'], 'label' => translate('Total Commission'), 'icon' => 'tcg.png'])
                    @include('vendor-views.withdraw._wallet-stat-card', ['amount' => $walletSummary['commissionGiven'], 'label' => translate('Commission given'), 'icon' => 'tcg.png', 'amountClass' => 'text-success'])
                    @if ($walletSummary['hasCommissionDue'])
                        @include('vendor-views.withdraw._withdrawable-balance-card')
                    @else
                        @include('vendor-views.withdraw._wallet-stat-card', ['amount' => $walletSummary['commissionDue'], 'label' => translate('Total Commission Due'), 'icon' => 'tcg.png'])
                    @endif
                    @include('vendor-views.withdraw._wallet-stat-card', ['amount' => $walletSummary['deliveryChargeEarned'], 'label' => translate('Total delivery charge earned'), 'icon' => 'tdce.png'])
                    @include('vendor-views.withdraw._wallet-stat-card', ['amount' => $walletSummary['totalTaxCollected'], 'label' => translate('Total Tax'), 'icon' => 'ttg.png'])
                </div>
            </div>
        </div>
    </div>
</div>

@if ($walletSummary['canPayCommissionDue'])
    @include('vendor-views.withdraw._pay-commission-due-modal')
@endif

@if ($auctionWallet)
    @include('auction::vendor-views.wallet._adjustment-modal')
    @push('script')
        <script src="{{ auctionDynamicAsset('js/auction-wallet.js') }}" defer></script>
    @endpush
@endif

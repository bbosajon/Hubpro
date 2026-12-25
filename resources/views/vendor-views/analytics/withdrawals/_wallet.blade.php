<div class="bo-section-label mb-1">{{ translate('Wallet and payouts') }}</div>
<div class="bo-section-caption">{{ translate('Your vendor wallet and withdraw requests by status') }}</div>
<div class="bo-kpis bo-kpis--4 bo-vendor-withdrawals__kpis mb-3">
    @foreach($cards as $card)
        <div class="bo-kpi bo-vendor-withdrawals__kpi--{{ $card['key'] }}">
            <div class="bo-kpi__label">{{ $card['label'] }}</div>
            <div class="bo-kpi__value" title="{{ $card['full_value'] }}">{{ $card['value'] }}</div>
            @if($card['action'])
                <a href="{{ $card['action']['url'] }}" class="bo-kpi__link text-capitalize">{{ $card['action']['label'] }} <i class="fi fi-rr-arrow-small-right"></i></a>
            @else
                <div class="bo-kpi__compare"><span class="bo-vendor-withdrawals__badge bo-vendor-withdrawals__badge--{{ $card['tone'] }}">{{ $card['badge'] }}</span><span>{{ $card['note'] }}</span></div>
                <div class="bo-bar__track bo-vendor-withdrawals__track" title="{{ $card['share'] }}%">
                    <div class="bo-bar__fill bo-vendor-withdrawals__fill--{{ $card['tone'] }}" style="width: {{ $card['share'] }}%"></div>
                </div>
            @endif
        </div>
    @endforeach
</div>

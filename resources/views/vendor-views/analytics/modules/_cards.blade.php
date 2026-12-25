<div class="bo-section-label mb-1">{{ translate('Modules side by side') }}</div>
<div class="bo-section-caption">{{ $hasAuction ? translate('Auction sales are winning bids on lots that have been paid for') : translate('Sales are order amounts of your orders in each module') }}</div>
<div class="row bo-vm-cards">
    @forelse($cards as $card)
        <div class="col-lg-{{ $cardColumns }}">
            <div class="bo-panel bo-vm-card">
                <span class="bo-vm-card__label bo-vm-card__label--{{ $card['key'] }}">{{ $card['label'] }}</span>
                <div class="bo-kpi__value bo-vm-card__value" title="{{ $card['full_sales'] }}">{{ $card['sales'] }}</div>
                <div class="bo-kpi__compare">@include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])<span>{{ $card['growth_note'] }}</span></div>
                <div class="bo-vm-card__metrics">
                    @foreach($card['lines'] as $line)
                        <div class="bo-vm-card__metric"><span class="bo-vm-card__metric-label">{{ $line[0] }}</span><strong class="bo-vm-card__metric-value" @if($line[2]) title="{{ $line[2] }}" @endif>{{ $line[1] }}</strong></div>
                    @endforeach
                </div>
            </div>
        </div>
    @empty
        <div class="col-12"><div class="bo-empty">{{ translate('No business module is active for your store') }}</div></div>
    @endforelse
</div>

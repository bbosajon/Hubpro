<div class="bo-section-label mb-1">{{ translate('Stock condition') }}</div>
<div class="bo-section-caption">{{ translate('Stock condition of your products') }} · {{ (isSingularCount($snapshot['total_products']) ? translate(':count product', ['count' => $snapshot['total_products']]) : translate(':count products', ['count' => $snapshot['total_products']])) }}</div>
<div class="bo-panel bo-stock-inhouse mb-4">
    <div class="bo-stock-inhouse__bands">
        <div class="bo-split">
            @foreach($bands as $band)
                @if($band['share'] > 0)
                    <div class="bo-split__part bo-split__part--{{ $band['key'] }}" style="width: {{ $band['share'] }}%"></div>
                @endif
            @endforeach
        </div>
        <div class="mt-3">
            @foreach($bands as $band)
                <div class="bo-stock-band">
                    <span class="bo-bar__name text-capitalize"><span class="bo-dot bo-dot--{{ $band['key'] }}"></span>{{ $band['label'] }}</span>
                    <span class="bo-bar__track"><span class="bo-bar__fill bo-bar__fill--{{ $band['key'] }} d-block" style="width: {{ $band['share'] }}%"></span></span>
                    <strong>{{ $band['count'] }}</strong>
                    <span class="bo-bar__meta">{{ $band['share'] }}%</span>
                </div>
            @endforeach
        </div>
    </div>
    <div class="bo-stock-inhouse__attention">
        <h3 class="bo-panel__title mb-3">{{ translate('Products requiring attention') }}</h3>
        @if(count($attention))
            <div class="bo-attention-grid">
                @foreach($attention as $product)
                    <div class="bo-attention-card bo-attention-card--{{ $product['band'] }}">
                        <div>
                            <div class="bo-attention-card__name">{{ $product['name'] }}</div>
                            <div class="bo-bar__meta">{{ $product['category'] }}</div>
                        </div>
                        <div class="text-end">
                            <div class="bo-attention-card__units">{{ $product['units'] }}</div>
                            <div class="bo-bar__meta">{{ translate('Units') }}</div>
                        </div>
                    </div>
                @endforeach
            </div>
        @else
            <div class="bo-empty">{{ translate('Every product is above the low stock limit') }}</div>
        @endif
    </div>
</div>

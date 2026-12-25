<div>
    <div class="bo-section-label">{{ translate('Promotion KPIs') }}</div>
    <div class="bo-section-caption">{{ translate('An order counts as promotional when it used a coupon (free delivery counts), a product discount or an extra discount.') }}</div>
    <div class="bo-kpis bo-kpis--4">
        @foreach($kpis as $card)
            <div class="bo-kpi">
                <div class="bo-kpi__label bo-vendor-promotions__kpi-label"><span class="bo-vendor-promotions__icon bo-vendor-promotions__icon--{{ $card['tone'] }}"><i class="fi {{ $card['icon'] }} bo-text-{{ $card['tone'] }}"></i></span><span>{{ $card['label'] }}</span></div>
                <div class="bo-kpi__value" @isset($card['full_value']) title="{{ $card['full_value'] }}" @endisset>{{ $card['value'] }}</div>
                <div class="bo-kpi__compare">
                    @if($card['growth'])
                        @include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])
                    @endif
                    <span @isset($card['note_title']) title="{{ $card['note_title'] }}" @endisset>{{ $card['note'] }}</span>
                </div>
                @isset($card['detail'])
                    <div class="bo-bar__meta">{{ $card['detail'] }}</div>
                @endisset
            </div>
        @endforeach
    </div>
</div>

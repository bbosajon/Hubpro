<div class="bo-section-label">{{ translate('Promotion summary') }}</div>
<div class="bo-summary-cards">
    @foreach($promotions as $item)
        <a href="{{ $item['url'] }}" class="bo-summary-card">
            <span class="bo-summary-card__head">
                <span class="bo-summary-card__label"><i class="fi {{ $item['icon'] }}"></i>{{ $item['label'] }}</span>
                <i class="fi fi-rr-arrow-small-right bo-summary-card__arrow"></i>
            </span>
            <span class="bo-summary-card__value">{{ number_format($item['count']) }}</span>
        </a>
    @endforeach
</div>

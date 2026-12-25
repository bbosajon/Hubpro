<div class="bo-section-label">{{ translate('Marketplace summary') }}</div>
<div class="bo-marketplace">
    @foreach($marketplace as $item)
        @if($item['url'])
            <a href="{{ $item['url'] }}" class="bo-marketplace__item">
                <span class="bo-marketplace__label"><i class="fi {{ $item['icon'] }}"></i> {{ $item['label'] }}</span>
                <span class="bo-marketplace__value">{{ $item['value'] }}</span>
                <i class="fi fi-rr-arrow-small-right bo-marketplace__arrow"></i>
            </a>
        @else
            <div class="bo-marketplace__item">
                <span class="bo-marketplace__label"><i class="fi {{ $item['icon'] }}"></i> {{ $item['label'] }}</span>
                <span class="bo-marketplace__value">{{ $item['value'] }}</span>
            </div>
        @endif
    @endforeach
</div>

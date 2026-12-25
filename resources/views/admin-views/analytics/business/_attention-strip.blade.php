<div class="bo-attention">
    @foreach($attention as $item)
        @if($item['url'])
            <a href="{{ $item['url'] }}" class="bo-attention__item">
                <span class="bo-attention__label">{{ $item['label'] }}</span>
                <span class="bo-attention__count {{ $item['urgent'] && $item['count'] > 0 ? 'bo-negative' : '' }}">{{ number_format($item['count']) }}</span>
            </a>
        @else
            <div class="bo-attention__item">
                <span class="bo-attention__label">{{ $item['label'] }}</span>
                <span class="bo-attention__count {{ $item['urgent'] && $item['count'] > 0 ? 'bo-negative' : '' }}">{{ number_format($item['count']) }}</span>
            </div>
        @endif
    @endforeach
</div>

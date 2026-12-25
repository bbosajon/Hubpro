<div class="bo-rates {{ count($rates) === 1 ? 'bo-rates--single' : '' }}">
    @foreach($rates as $rate)
        <div class="bo-rates__item" title="{{ $rate['title'] }}">
            <span>{{ $rate['label'] }}</span>
            <span class="bo-rates__value {{ $rate['alert'] ? 'bo-negative' : '' }}">{{ $rate['value'] }}</span>
        </div>
    @endforeach
</div>

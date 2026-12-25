<span class="bo-growth bo-growth--{{ $growth['tone'] }}">
    @if($growth['direction'] === 'up')
        <i class="fi fi-rr-arrow-small-up"></i>
    @elseif($growth['direction'] === 'down')
        <i class="fi fi-rr-arrow-small-down"></i>
    @endif
    {{ $growth['text'] }}
</span>

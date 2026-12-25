@foreach($effects as $effect)
    <div class="d-flex justify-content-between gap-3 text-nowrap">
        <span>{{ $effect['party'] }} <span class="bo-bar__meta">· {{ $effect['balance'] }}</span></span>
        <strong class="bo-text-{{ $effect['tone'] }}">{{ $effect['amount'] }}</strong>
    </div>
    @if($effect['breakdown'])
        <div class="bo-bar__meta">{{ $effect['breakdown'] }}</div>
    @endif
@endforeach

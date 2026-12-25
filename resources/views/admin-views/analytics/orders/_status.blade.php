<div class="bo-section-label mb-1">{{ translate('Order status') }}</div>
<div class="bo-section-caption">{{ translate('Distribution of orders across current statuses') }}</div>
<div class="bo-card bo-status bo-order-status-board mb-4">
    <div class="bo-status__chart">
        <div class="bo-status__stack">
            @foreach($statusBuckets as $bucket)
                @if($bucket['share'] > 0)
                    <span class="bo-status__segment bo-status--{{ $bucket['tone'] ?? $bucket['key'] }}" style="width: {{ $bucket['share'] }}%" title="{{ $bucket['label'] }} {{ $bucket['share'] }}%"></span>
                @endif
            @endforeach
        </div>
        @isset($statusTotal)
            <div class="bo-status__row">
                <span class="bo-status__name"><span class="bo-dot bo-status--total"></span>{{ $statusTotal['label'] }}</span>
                <span class="bo-bar__track bo-status__track"><span class="bo-bar__fill bo-status--total" style="width: {{ $statusTotal['share'] }}%"></span></span>
                <span class="bo-bar__amount" @if($statusTotal['full_value'] ?? null) title="{{ $statusTotal['full_value'] }}" @endif>{{ $statusTotal['value'] }}</span>
                <span class="bo-bar__meta">{{ number_format($statusTotal['share'], 1) }}%</span>
            </div>
        @endisset
        @foreach($statusBuckets as $bucket)
            <div class="bo-status__row">
                <span class="bo-status__name"><span class="bo-dot bo-status--{{ $bucket['tone'] ?? $bucket['key'] }}"></span>{{ $bucket['label'] }}</span>
                <span class="bo-bar__track bo-status__track"><span class="bo-bar__fill bo-status--{{ $bucket['tone'] ?? $bucket['key'] }}" style="width: {{ $bucket['share'] }}%"></span></span>
                <span class="bo-bar__amount" @if($bucket['full_value'] ?? null) title="{{ $bucket['full_value'] }}" @endif>{{ $bucket['value'] }}</span>
                <span class="bo-bar__meta">{{ number_format($bucket['share'], 1) }}%</span>
            </div>
        @endforeach
    </div>
    <div class="bo-status__cards">
        @isset($statusTotal)
            <div class="bo-status__card">
                <span class="bo-status__pill bo-status-pill--total">{{ $statusTotal['label'] }}</span>
                <div class="bo-status__value" @if($statusTotal['full_value'] ?? null) title="{{ $statusTotal['full_value'] }}" @endif>{{ $statusTotal['value'] }}</div>
            </div>
        @endisset
        @foreach($statusBuckets as $bucket)
            <div class="bo-status__card">
                <span class="bo-status__pill bo-status-pill--{{ $bucket['tone'] ?? $bucket['key'] }}">{{ $bucket['label'] }}</span>
                <div class="bo-status__value" @if($bucket['full_value'] ?? null) title="{{ $bucket['full_value'] }}" @endif>{{ $bucket['value'] }}</div>
                <div class="bo-bar__meta" @if($bucket['full_of_total'] ?? null) title="{{ $bucket['full_of_total'] }}" @endif>{{ $bucket['of_total'] }}</div>
            </div>
        @endforeach
    </div>
</div>

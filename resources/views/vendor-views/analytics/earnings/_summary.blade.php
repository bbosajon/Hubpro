<div class="bo-section-label mb-1">{{ translate('Earnings summary') }}</div>
<div class="bo-section-caption">{{ translate('This period against the previous period') }}</div>
<div class="bo-kpis bo-kpis--3 mb-3">
    @foreach($summary as $card)
        <div class="bo-kpi">
            <div class="bo-kpi__label">{{ $card['label'] }}</div>
            <div class="bo-kpi__value" title="{{ $card['full_value'] }}">{{ $card['value'] }}</div>
            <div class="bo-kpi__compare">@include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])<span title="{{ $card['full_previous'] }}">{{ translate('Prev. period') }} {{ $card['previous'] }}</span></div>
            <div class="bo-bar__track mt-2"><div class="bo-bar__fill bo-bar__fill--{{ $card['tone'] }}" style="width: {{ $card['bar'] }}%"></div></div>
            <div class="bo-bar__meta">{{ $card['note'] }}</div>
        </div>
    @endforeach
</div>
<div class="bo-panel bo-finance-breakdown bo-vendor-earnings__settlement mb-3">
    <div class="bo-section-label">{{ translate('Settlement status') }}</div>
    @if($settlement['total'] > 0)
        <div class="bo-split">
            @foreach($settlement['items'] as $item)
                @if($item['share'] > 0)
                    <div class="bo-split__part bo-split__part--{{ $item['key'] }}" style="width: {{ $item['share'] }}%" title="{{ $item['label'] }} {{ $item['share'] }}%">{{ $item['share'] }}%</div>
                @endif
            @endforeach
        </div>
        <div class="bo-finance-breakdown__legend">
            @foreach($settlement['items'] as $item)
                <span><span class="bo-dot bo-dot--{{ $item['key'] }}"></span>{{ $item['legend'] }}: <span title="{{ $item['full_value'] }}">{{ $item['value'] }}</span> ({{ $item['share'] }}%) · {{ (isSingularCount(number_format($item['count'])) ? translate(':count order', ['count' => number_format($item['count'])]) : translate(':count orders', ['count' => number_format($item['count'])])) }}</span>
            @endforeach
        </div>
        <p class="bo-vendor-earnings__note">{{ $settlement['note'] }}</p>
    @else
        <div class="bo-empty">{{ translate('No earnings in this period') }}</div>
    @endif
</div>
<div class="bo-attention bo-attention--2 mb-4">
    @foreach($wallet as $item)
        <div class="bo-attention__item" title="{{ $item['note'] }}">
            <span class="bo-attention__label">{{ $item['label'] }}</span>
            <span class="bo-attention__count">{{ $item['value'] }}</span>
        </div>
    @endforeach
</div>

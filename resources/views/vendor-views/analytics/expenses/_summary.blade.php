<div class="bo-section-label mb-1">{{ translate('Expense summary') }}</div>
<div class="bo-section-caption">{{ translate('This period against the previous period') }}</div>
<div class="bo-kpis bo-kpis--3 mb-3">
    @foreach($summary as $card)
        <div class="bo-kpi">
            <div class="bo-kpi__label">{{ $card['label'] }}</div>
            <div class="bo-kpi__value" title="{{ $card['full_value'] }}">{{ $card['value'] }}</div>
            <div class="bo-kpi__compare">@include('admin-views.analytics.partials._growth-badge', ['growth' => $card['growth']])<span title="{{ translate('Prev. period') }} {{ $card['full_previous'] }}">{{ translate('Vs prev. period') }}</span></div>
            <div class="bo-bar__track mt-2"><div class="bo-bar__fill bo-bar__fill--{{ $card['tone'] }}" style="width: {{ $card['bar'] }}%"></div></div>
            <div class="bo-bar__meta">{{ $card['note'] }}</div>
        </div>
    @endforeach
</div>
<div class="bo-panel bo-finance-breakdown mb-4">
    <div class="bo-section-label">{{ translate('Expense share of order sales') }}</div>
    @if($share['has_sales'])
        <div class="bo-split" role="img" aria-label="{{ translate('Order sales kept') }} {{ $share['kept_share'] }}%, {{ translate('Expense') }} {{ $share['expense_share'] }}%">
            @if($share['kept_share'] > 0)
                <div class="bo-split__part bo-split__part--navy" style="width: {{ $share['kept_share'] }}%" title="{{ translate('Order sales kept') }} {{ $share['kept_share'] }}%">{{ $share['kept_share'] }}%</div>
            @endif
            @if($share['expense_share'] > 0)
                <div class="bo-split__part bo-split__part--expenses" style="width: {{ $share['expense_share'] }}%" title="{{ translate('Expense') }} {{ $share['expense_share'] }}%">{{ $share['expense_share'] }}%</div>
            @endif
        </div>
        <div class="bo-finance-breakdown__legend">
            <span><span class="bo-dot bo-dot--navy"></span>{{ translate('Order sales') }}: <span title="{{ $share['full_sales'] }}">{{ $share['sales'] }}</span></span>
            <span><span class="bo-dot bo-dot--expenses"></span>{{ translate('Total expense') }}: <span title="{{ $share['full_expense'] }}">{{ $share['expense'] }}</span> ({{ $share['expense_share'] }}%)</span>
        </div>
        <p class="bo-vendor-expenses__note">{{ translate('Expense = coupon discounts you funded + free shipping you covered + extra discounts you gave. The lower the share, the more of each sale stays with you.') }}</p>
    @else
        <div class="bo-empty">{{ translate('No order sales in this period') }}</div>
    @endif
</div>

<div class="bo-section-label mb-1" id="earnings-calculation">{{ translate('How your earnings add up') }}</div>
<div class="bo-section-caption">{{ translate('Item sales minus discounts you funded and commission, plus delivery charges, with tax shown separately') }}</div>
<div class="bo-panel mb-4">
    <div class="bo-panel__head"><h3 class="bo-panel__title">{{ translate('Earnings calculation') }}</h3></div>
    @foreach($calculation['rows'] as $row)
        <div class="mb-3">
            <div class="bo-bar__row"><span class="bo-bar__name">{{ $row['label'] }}</span><span class="bo-bar__meta">{{ $row['share'] }}%</span><span class="bo-bar__amount" title="{{ $row['full_value'] }}">{{ $row['value'] }}</span></div>
            <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--{{ $row['tone'] }}" style="width: {{ $row['bar'] }}%"></div></div>
        </div>
    @endforeach
    @foreach([$calculation['before_tax'], $calculation['tax'], $calculation['total']] as $row)
        <div class="mb-3">
            <div class="bo-bar__row"><span class="bo-bar__name {{ $loop->last ? 'font-weight-bold' : '' }}">{{ $loop->last ? '= ' : '' }}{{ $row['label'] }}</span><span class="bo-bar__meta">{{ $row['share'] }}%</span><span class="bo-bar__amount" title="{{ $row['full_value'] }}">{{ $row['value'] }}</span></div>
            <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--{{ $row['tone'] }}" style="width: {{ $row['bar'] }}%"></div></div>
            @if($loop->index === 1 && $calculation['tax_note'])
                <div class="bo-bar__meta mt-1">{{ $calculation['tax_note'] }}</div>
            @endif
        </div>
    @endforeach
    @if($calculation['is_netted'])
        <div class="bo-bar__meta">{{ translate('The ledger does not cover this period yet, so item sales already have discounts and delivery netted in.') }}</div>
    @endif
    <div class="bo-callout bo-tint-blue mt-3 bo-vendor-earnings__you-earning">
        <div>
            <div class="bo-callout__title bo-text-blue">{{ translate('My earnings') }}</div>
            <div class="bo-vendor-earnings__you-earning-figure">
                <span class="bo-kpi__value bo-kpi__value--sm bo-text-blue" title="{{ $calculation['full_earnings'] }}">{{ $calculation['earnings'] }}</span>
                <span @if($calculation['earnings_growth_title']) title="{{ $calculation['earnings_growth_title'] }}" @endif>@include('admin-views.analytics.partials._growth-badge', ['growth' => $calculation['earnings_growth']])</span>
                <span class="bo-bar__meta" title="{{ translate('Prev. period :amount', ['amount' => $calculation['full_previous_earnings']]) }}">{{ translate('Prev. period :amount', ['amount' => $calculation['previous_earnings']]) }}</span>
            </div>
        </div>
        <div>
            <div class="bo-callout__title bo-text-blue">{{ translate('You keep') }}</div>
            <div class="bo-vendor-earnings__you-earning-figure">
                <span class="bo-kpi__value bo-kpi__value--sm bo-text-blue">{{ $calculation['keep_rate'] }}%</span>
                <span class="bo-bar__meta">{{ translate('Of every :amount of order sales, before tax', ['amount' => getCurrencySymbol(currencyCode: getCurrencyCode()).'1']) }}</span>
            </div>
        </div>
    </div>
</div>

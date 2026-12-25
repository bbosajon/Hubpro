<div class="bo-section-label mb-1">{{ translate('Earnings by module and product type') }}</div>
<div class="bo-section-caption">{{ translate('Shares are taken from one total in each block') }}</div>
<div class="bo-kpis bo-kpis--3 mb-4">
    @foreach([['title' => translate('By product type'), 'caption' => $productTypeCaption, 'rows' => $byProductType, 'tone' => 'navy'], ['title' => translate('By module'), 'caption' => null, 'rows' => $byModule, 'tone' => 'good']] as $block)
        <div class="bo-kpi">
            <h3 class="bo-panel__title mb-2">{{ $block['title'] }}</h3>
            @if($block['caption'])
                <div class="bo-bar__meta mb-2">{{ $block['caption'] }}</div>
            @endif
            @forelse($block['rows'] as $row)
                <div class="mb-2">
                    <div class="bo-bar__row"><span class="bo-bar__name">{{ $row['label'] }}</span><span class="bo-bar__meta">{{ number_format((float) $row['share'], 1) }}%</span><span class="bo-bar__amount" title="{{ $row['full_value'] }}">{{ $row['value'] }}</span></div>
                    <div class="bo-bar__track"><div class="bo-bar__fill bo-bar__fill--{{ $block['tone'] }}" style="width: {{ $row['share'] }}%"></div></div>
                </div>
            @empty
                <div class="bo-empty">{{ translate('Nothing recorded in this period') }}</div>
            @endforelse
        </div>
    @endforeach
    <div class="bo-kpi">
        <h3 class="bo-panel__title mb-2">{{ translate('Period comparison') }}</h3>
        <div class="bo-pl">
            <div><span class="bo-bar__meta">{{ $filters['current_label'] }}</span><strong title="{{ $comparison['full_current'] }}">{{ $comparison['current'] }}</strong></div>
            <div><span class="bo-bar__meta">{{ $filters['previous_label'] }}</span><strong title="{{ $comparison['full_previous'] }}">{{ $comparison['previous'] }}</strong></div>
            <div class="bo-pl__total"><span>{{ translate('Total growth') }}</span><span @if($comparison['growth_title']) title="{{ $comparison['growth_title'] }}" @endif>@include('admin-views.analytics.partials._growth-badge', ['growth' => $comparison['growth']])</span></div>
        </div>
    </div>
</div>

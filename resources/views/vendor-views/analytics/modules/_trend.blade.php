<div class="bo-card bo-trend">
    <div class="bo-panel__head mb-0">
        <div>
            <div class="bo-section-label mb-1">{{ translate('Module trend') }}</div>
            <div class="bo-section-caption mb-0 mt-0">{{ $hasAuction ? translate('Retail and wholesale over time; auction appears in the totals only') : translate('Sales, orders and earnings per module over time') }}</div>
        </div>
        <div class="d-flex flex-wrap gap-2">
            <div class="bo-segmented" role="tablist" aria-label="{{ translate('Metric') }}">
                @foreach($trend['tabs'] as $key => $label)
                    <button type="button" role="tab" class="{{ $key === 'sales' ? 'active' : '' }}" data-panel-tab="{{ $key }}" data-panel-group="module-trend" aria-selected="{{ $key === 'sales' ? 'true' : 'false' }}">{{ $label }}</button>
                @endforeach
            </div>
            @if($filters['has_interval_choice'])
                <div class="bo-segmented" role="group" aria-label="{{ translate('Interval') }}">
                    @foreach($filters['intervals'] as $value => $label)
                        <button type="button" class="{{ $filters['interval'] === $value ? 'active' : '' }}" data-report-interval-button="{{ $value }}">{{ $label }}</button>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
    @foreach($trend['charts'] as $key => $chart)
        <div class="{{ $key === 'sales' ? '' : 'd-none' }}" data-panel="{{ $key }}" data-panel-group="module-trend">
            <div id="module-trend-{{ $key }}" class="bo-trend__chart mt-3" data-chart-height="260" data-report-chart="{{ json_encode($chart) }}"></div>
        </div>
    @endforeach
</div>
@if(count($returnRates))
    <div class="bo-attention bo-attention--{{ count($returnRates) }} bo-vm-returns">
        @foreach($returnRates as $rate)
            <div class="bo-attention__item">
                <span class="bo-vm-returns__text"><span class="bo-attention__label">{{ $rate['label'] }}</span><span class="bo-vm-returns__note">{{ $rate['note'] }}</span></span>
                <span class="bo-attention__count">{{ $rate['value'] }}</span>
            </div>
        @endforeach
    </div>
@endif

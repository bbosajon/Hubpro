<div class="bo-card bo-trend">
    <div class="bo-panel__head mb-0">
        <div>
            <div class="bo-section-label mb-1">{{ translate('Tax trend') }}</div>
            <div class="bo-section-caption mb-0 mt-0">{{ translate('Tax collected on your delivered orders over time') }}</div>
        </div>
        <div class="d-flex flex-wrap gap-2 align-items-center">
            @if($filters['has_interval_choice'])
                <div class="bo-segmented" role="group" aria-label="{{ translate('Interval') }}">
                    @foreach($filters['intervals'] as $value => $label)
                        <button type="button" class="{{ $filters['interval'] === $value ? 'active' : '' }}" data-report-interval-button="{{ $value }}">{{ $label }}</button>
                    @endforeach
                </div>
            @endif
        </div>
    </div>
    <div class="bo-trend__legend mt-2">
        <span class="bo-legend bo-legend--current">{{ $filters['current_label'] }}</span>
    </div>
    <div id="vendor-tax-trend-chart" class="bo-trend__chart mt-3" data-report-chart="{{ json_encode($trend) }}"></div>
</div>

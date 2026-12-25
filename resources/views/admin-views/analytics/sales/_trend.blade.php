<div class="bo-card bo-trend">
    <div class="bo-panel__head mb-0">
        <div>
            <div class="bo-section-label mb-1">{{ translate('Sales trend') }}</div>
            <div class="bo-section-caption mb-0 mt-0">{{ translate('Sales amount over time') }}</div>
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
    <div class="bo-trend__legend">
        <span class="bo-legend bo-legend--current">{{ $filters['current_label'] }}</span>
    </div>
    <div id="sales-trend-chart" class="bo-trend__chart" data-report-chart="{{ json_encode($trend) }}"></div>
</div>

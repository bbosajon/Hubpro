<div class="bo-section-label mb-1">{{ translate('User growth') }}</div>
<div class="bo-section-caption">{{ translate('Track how the overall user base changes over the selected period') }}</div>
<div class="bo-card bo-trend">
    <div class="bo-panel__head mb-0">
        <div>
            <div class="bo-section-label mb-1">{{ translate('Overall user growth trend') }}</div>
            <div class="bo-section-caption mb-0 mt-0">{{ $hasDeliverymen ? translate('New customers, vendors and deliverymen over time') : translate('New customers and vendors over time') }}</div>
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
        <span class="bo-legend bo-legend--violet">{{ translate('New users') }}</span>
    </div>
    <div id="overall-user-chart" class="bo-trend__chart" data-report-chart="{{ json_encode($overallTrend) }}"></div>
</div>

<div class="bo-card bo-trend">
    <div class="bo-panel__head mb-0">
        <div>
            <div class="bo-section-label mb-1">{{ translate('Payout trend') }}</div>
            <div class="bo-section-caption mb-0 mt-0">{{ translate('Withdrawn vs pending · by request and approval date') }}</div>
        </div>
        @if($filters['has_interval_choice'])
            <div class="bo-segmented" role="group" aria-label="{{ translate('Interval') }}">
                @foreach($filters['intervals'] as $value => $label)
                    <button type="button" class="{{ $filters['interval'] === $value ? 'active' : '' }}" data-report-interval-button="{{ $value }}">{{ $label }}</button>
                @endforeach
            </div>
        @endif
    </div>
    <div id="withdrawal-trend-chart" class="bo-trend__chart mt-3" data-report-chart="{{ json_encode($trend) }}"></div>
</div>

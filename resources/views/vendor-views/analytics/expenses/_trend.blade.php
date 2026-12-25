<div class="bo-card bo-trend">
    <div class="bo-panel__head mb-0">
        <div>
            <h3 class="bo-panel__title">{{ translate('Expense trend') }}</h3>
            <div class="bo-bar__meta">{{ translate('Total expense over time, by order date') }}</div>
        </div>
        @if($filters['has_interval_choice'])
            <div class="bo-segmented" role="group" aria-label="{{ translate('Interval') }}">
                @foreach($filters['intervals'] as $value => $label)
                    <button type="button" class="{{ $filters['interval'] === $value ? 'active' : '' }}" aria-pressed="{{ $filters['interval'] === $value ? 'true' : 'false' }}" data-report-interval-button="{{ $value }}">{{ $label }}</button>
                @endforeach
            </div>
        @endif
    </div>
    <div id="expense-trend-chart" class="bo-trend__chart mt-2" data-report-chart="{{ json_encode($trend) }}"></div>
</div>

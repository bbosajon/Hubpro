@if($filters['has_interval_choice'])
    <div class="bo-segmented" role="group" aria-label="{{ translate('Interval') }}">
        @foreach($filters['intervals'] as $value => $label)
            <button type="button" class="{{ $filters['interval'] === $value ? 'active' : '' }}" data-report-interval-button="{{ $value }}">{{ $label }}</button>
        @endforeach
    </div>
@endif

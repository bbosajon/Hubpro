<div class="d-flex align-items-start gap-2 py-2 {{ ($isLast ?? false) ? '' : 'border-bottom' }}">
    <span class="text-muted min-w-120 w-120 flex-shrink-0">{{ $label }}</span>
    @if (filled($value))
        @if (!empty($href))
            <a href="{{ $href }}" class="fw-medium text-break">{{ $value }}</a>
        @else
            <span class="fw-medium text-break">{{ $value }}</span>
        @endif
    @else
        <span class="text-muted font-italic">{{ translate('No data found') }}</span>
    @endif
</div>

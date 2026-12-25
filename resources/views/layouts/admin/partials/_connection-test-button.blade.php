<button type="button"
        class="btn btn-outline-primary {{ $buttonClass ?? 'px-3 px-sm-4' }} d-inline-flex justify-content-center align-items-center gap-2 connection-test-button {{ getDemoModeFormButton(type: 'class') }}"
        data-route="{{ $route ?? '' }}"
        data-testing-text="{{ translate('Testing') }}..."
        @isset($browserProbe)
            data-browser-probe="{{ $browserProbe }}"
            data-probe-url="{{ route('admin.settings.third-party.connection-probe') }}"
            data-probe-key-field="{{ $probeKeyField }}"
            data-probe-check-label="{{ $probeCheckLabel ?? '' }}"
            data-probe-success-text="{{ $probeSuccessText ?? '' }}"
            data-probe-failure-text="{{ $probeFailureText ?? '' }}"
            data-probe-missing-key-text="{{ translate('Enter the key to test the connection') }}"
            data-passed-text="{{ translate('Passed') }}"
            data-failed-text="{{ translate('Failed') }}"
        @endisset>
    <span class="spinner-border spinner-border-sm d-none connection-test-spinner" aria-hidden="true"></span>
    <i class="fi fi-sr-plug d-flex connection-test-icon"></i>
    <span class="connection-test-label">{{ $label ?? translate('Test connection') }}</span>
</button>
@once
    @push('script')
        <script src="{{ dynamicAsset(path: 'public/assets/backend/admin/js/third-party/connection-test.js') }}"></script>
    @endpush
@endonce

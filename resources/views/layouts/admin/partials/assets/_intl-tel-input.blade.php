@pushOnce('library_css', 'intl-tel-input-intltelinput-css')
    <link rel="stylesheet" href="{{ dynamicAsset(path: 'public/assets/backend/libs/intl-tel-input/css/intlTelInput.css') }}">
@endPushOnce
@pushOnce('library_script', 'intl-tel-input-intltelinput-js')
    <script src="{{ dynamicAsset(path: 'public/assets/backend/libs/intl-tel-input/js/intlTelInput.js') }}"></script>
@endPushOnce
@pushOnce('library_script', 'intl-tel-input-utils-js')
    <script src="{{ dynamicAsset(path: 'public/assets/backend/libs/intl-tel-input/js/utils.js') }}"></script>
@endPushOnce
@pushOnce('library_script', 'intl-tel-input-intltelinout-validation-js')
    <script src="{{ dynamicAsset(path: 'public/assets/backend/libs/intl-tel-input/js/intlTelInout-validation.js') }}"></script>
@endPushOnce

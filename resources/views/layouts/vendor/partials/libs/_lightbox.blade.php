@pushOnce('lib_css', 'vendor-lib-lightbox-css')
    <link rel="stylesheet" href="{{ dynamicAsset(path: 'public/css/lightbox.css') }}">
@endPushOnce
@pushOnce('script', 'vendor-lib-lightbox')
    <script src="{{ dynamicAsset(path: 'public/js/lightbox.min.js') }}"></script>
@endPushOnce

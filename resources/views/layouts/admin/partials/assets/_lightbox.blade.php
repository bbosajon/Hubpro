@pushOnce('library_css', 'lightbox-lightbox-css')
    <link rel="stylesheet" href="{{ dynamicAsset(path: 'public/assets/new/back-end/libs/lightbox/lightbox.css') }}">
@endPushOnce
@pushOnce('library_script', 'lightbox-lightbox-min-js')
    <script src="{{ dynamicAsset(path: 'public/assets/new/back-end/libs/lightbox/lightbox.min.js') }}"></script>
@endPushOnce

@foreach ($homeCategorySectionsRemainingPages as $page => $sectionCount)
    <div class="d-flex flex-column gap-20" data-home-category-sections-page="{{ $page }}">
        @for ($section = 0; $section < $sectionCount; $section++)
            @include('web-views.partials._category-wise-product-skeleton')
        @endfor
        <div class="container rtl text-center d-none" data-home-category-sections-retry>
            <button type="button" class="btn btn-sm btn-outline-primary" data-home-category-sections-load-more>{{ translate('Load more') }}</button>
        </div>
    </div>
@endforeach

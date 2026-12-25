@if ($homeCategories->isNotEmpty())
    <div class="d-flex flex-column gap-3" data-home-category-sections @if ($homeCategorySectionsNextPage !== null) data-home-category-sections-url="{{ $homeCategorySectionsUrl }}" @endif>
        @include('theme-views.partials._home-category-sections')
        @foreach ($homeCategorySectionsRemainingPages as $page => $sectionCount)
            <div class="d-flex flex-column gap-3" data-home-category-sections-page="{{ $page }}">
                @for ($section = 0; $section < $sectionCount; $section++)
                    @include('theme-views.partials._home-category-section-skeleton')
                @endfor
                <div class="container text-center d-none" data-home-category-sections-retry>
                    <button type="button" class="btn btn-outline-primary text-capitalize" data-home-category-sections-load-more>{{ translate('Load more') }}</button>
                </div>
            </div>
        @endforeach
    </div>
@endif

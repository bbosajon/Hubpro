<div id="searchLoaderOverlay" class="search-loader-overlay d-none">
    <div class="loader-spinner"></div>
</div>
@if (count($groups) > 0)
    <form id="advanceSearchRecentForm" action="{{ $recentSearchUrl }}" method="POST" class="d-none">
        @csrf
        <input type="hidden" name="routeName">
        <input type="hidden" name="routeUri">
        <input type="hidden" name="searchKeyword">
        <input type="hidden" name="business_module">
        <input type="hidden" name="type">
        <input type="hidden" name="image">
    </form>
    @if (! $recent && (count($groups) > 1 || $activeType !== null))
        <div class="advance-search-type-chips" role="tablist" aria-label="{{ translate('Search Result') }}">
            <button type="button" role="tab" aria-selected="{{ $activeType === null ? 'true' : 'false' }}"
                class="advance-search-type-chip {{ $activeType === null ? 'active' : '' }}" data-type="">
                {{ translate('All') }}
            </button>
            @foreach ($groups as $group)
                <button type="button" role="tab" aria-selected="{{ $activeType === $group['type'] ? 'true' : 'false' }}"
                    class="advance-search-type-chip {{ $activeType === $group['type'] ? 'active' : '' }}" data-type="{{ $group['type'] }}">
                    <span>{{ $group['label'] }}</span>
                    <span class="advance-search-type-chip-count">{{ $group['count'] }}</span>
                </button>
            @endforeach
        </div>
    @else
        <div class="fs-14 fw-medium text-center text-body-light">
            {{ $recent ? translate('Recent Search') : translate('Search Result') }}
        </div>
    @endif
    <div class="search-list d-flex flex-column">
        @foreach ($groups as $group)
            <h6 class="fs-14 fw-bold text-body-light mt-1 mb-1">
                {{ $group['label'] }}
            </h6>
            @foreach ($group['items'] as $item)
                <div class="search-item-wrapper">
                    <a href="{{ $item['url'] }}"
                        class="search-list-item d-flex align-items-start gap-3 p-3 text-decoration-none text-reset"
                        data-route-name="{{ $item['title'] }}"
                        data-route-uri="{{ $item['uri'] }}"
                        data-search-keyword="{{ $item['search_keyword'] }}"
                        data-business-module="{{ $item['business_module'] }}"
                        data-type="{{ $item['type'] }}"
                        data-image="{{ $item['image'] }}">
                        @if ($item['image'])
                            <div>
                                <img src="{{ $item['image'] }}" alt="{{ $item['title'] }}"
                                    class="rounded border object-fit-cover aspect-1"
                                    width="40" height="40">
                            </div>
                        @endif
                        <div class="d-flex gap-3 align-items-center justify-content-between w-100">
                            <div class="d-flex flex-column flex-grow-1 text-start">
                                <h5 class="fs-14 line-1 mb-1">@foreach ($item['title_segments'] as $segment)<{{ $segment['is_match'] ? 'mark' : 'span' }}>{{ $segment['text'] }}</{{ $segment['is_match'] ? 'mark' : 'span' }}>@endforeach</h5>
                                <p class="text-muted fs-12 mb-0 text-break">{{ $item['subtitle'] }}</p>
                            </div>
                        </div>
                    </a>
                </div>
            @endforeach
            @if ($group['has_more'])
                <button type="button" class="btn btn-link btn-sm align-self-start px-3 advance-search-show-more"
                    data-type="{{ $group['type'] }}" data-page="{{ $group['next_page'] }}">
                    {{ translate('Show more') }}
                </button>
            @endif
        @endforeach
    </div>
@elseif ($keyword === '')
    <div class="d-flex flex-column gap-3 align-items-center justify-content-center min-h-300 rounded text-body-light">
        <img width="40" height="40" class="svg"
            src="{{ dynamicAsset(path: 'public/assets/new/back-end/img/empty-state-icon/before-search.svg') }}"
            alt="{{ translate('Search') }}">
        <span class="fs-16">{{ translate('Write something to get search results') }}</span>
    </div>
@else
    <div class="d-flex flex-column gap-3 align-items-center justify-content-center min-h-300 rounded text-body-light">
        <img width="40" height="40" class="svg"
            src="{{ dynamicAsset(path: 'public/assets/new/back-end/img/empty-state-icon/no-result-found.svg') }}"
            alt="{{ translate('No result found') }}">
        <span class="fs-16">{{ translate('No result found') }}</span>
    </div>
@endif

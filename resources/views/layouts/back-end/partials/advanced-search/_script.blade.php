@push('script')
    <script>
        (function () {
            'use strict';

            const SEARCH_DEBOUNCE_MS = 300;

            let activeIndex = -1;
            let activeType = null;
            let requestedKey = null;
            let currentRequest = null;
            let debounceTimer = null;

            function getSearchModal() {
                return $('#advanceSearchModal');
            }

            function getSearchInput() {
                return $('#advance-search-input-global');
            }

            function getResultItems() {
                return $('#searchResults .search-item-wrapper');
            }

            function highlightItem(index) {
                const items = getResultItems();
                items.removeClass('active-item');

                if (index < 0 || index >= items.length) {
                    return;
                }

                const currentItem = $(items[index]).addClass('active-item');
                const link = currentItem.find('.search-list-item')[0];
                const container = document.querySelector('#searchResults');

                if (!link || !container) {
                    return;
                }

                const itemRect = link.getBoundingClientRect();
                const containerRect = container.getBoundingClientRect();

                if (itemRect.top < containerRect.top || itemRect.bottom > containerRect.bottom) {
                    link.scrollIntoView({behavior: 'auto', block: 'nearest'});
                }
            }

            function toggleLoader(isVisible) {
                $('#searchLoaderOverlay').toggleClass('d-none', !isVisible);
            }

            function renderError(xhr) {
                const errors = xhr.responseJSON && Array.isArray(xhr.responseJSON.errors) ? xhr.responseJSON.errors : [];
                const message = errors.length > 0 && errors[0].message ? errors[0].message : $('#advanceSearchErrorTemplate').data('fallback-message');
                const errorState = $($('#advanceSearchErrorTemplate').html().trim());

                errorState.find('.advance-search-error-message').text(message);
                $('#searchResults').empty().append(errorState);
                activeIndex = -1;
            }

            function runQuery(keyword, type, page) {
                const searchKeyword = (keyword || '').trim();
                const requestKey = [searchKeyword, type || '', page || 1].join('|');

                if (requestedKey === requestKey) {
                    return;
                }

                requestedKey = requestKey;

                if (currentRequest) {
                    currentRequest.abort();
                }

                const requestData = {business_module: getSearchModal().data('business-module')};

                if (searchKeyword !== '') {
                    requestData.keyword = searchKeyword;
                }

                if (searchKeyword !== '' && type) {
                    requestData.type = type;
                    requestData.page = page || 1;
                }

                toggleLoader(true);

                currentRequest = $.ajax({
                    type: 'GET',
                    url: getSearchModal().data('search-url'),
                    data: requestData,
                    dataType: 'json',
                    success: function (response) {
                        if (requestKey !== requestedKey) {
                            return;
                        }

                        $('#searchResults').empty().html(response.htmlView);
                        activeIndex = searchKeyword !== '' && getResultItems().length > 0 ? 0 : -1;
                        highlightItem(activeIndex);
                    },
                    error: function (xhr, status) {
                        if (status === 'abort' || requestKey !== requestedKey) {
                            return;
                        }

                        requestedKey = null;
                        renderError(xhr);
                    },
                    complete: function (xhr) {
                        if (xhr === currentRequest) {
                            currentRequest = null;
                            toggleLoader(false);
                        }
                    }
                });
            }

            function openResult(link) {
                const form = $('#advanceSearchRecentForm');

                if (!form.length) {
                    window.location.href = link.attr('href');
                    return;
                }

                if (form.data('submitted')) {
                    return;
                }

                form.find('[name="routeName"]').val(link.data('route-name'));
                form.find('[name="routeUri"]').val(link.data('route-uri'));
                form.find('[name="searchKeyword"]').val(link.data('search-keyword'));
                form.find('[name="business_module"]').val(link.data('business-module'));
                form.find('[name="type"]').val(link.data('type'));
                form.find('[name="image"]').val(link.data('image'));
                form.data('submitted', true);
                form.trigger('submit');
            }

            $(document).ready(function () {
                const isMac = (navigator.platform || '').toLowerCase().includes('mac');

                $(document).on('click', '#v2-header-search', function (event) {
                    event.preventDefault();
                    getSearchModal().modal('show');
                });

                $(document).on('keydown', function (event) {
                    const isShortcutModifier = isMac ? event.metaKey : event.ctrlKey;

                    if (isShortcutModifier && (event.key === 'k' || event.key === 'K')) {
                        event.preventDefault();
                        getSearchModal().modal('show');
                    }
                });

                $(document).on('input', '#advance-search-input-global', function () {
                    const searchKeyword = $(this).val().trim();

                    activeIndex = -1;
                    highlightItem(activeIndex);
                    clearTimeout(debounceTimer);

                    if (searchKeyword === '') {
                        activeType = null;
                        runQuery('', null, 1);
                        return;
                    }

                    debounceTimer = setTimeout(function () {
                        runQuery(searchKeyword, activeType, 1);
                    }, SEARCH_DEBOUNCE_MS);
                });

                $(document).on('click', '#searchResults .advance-search-type-chip', function () {
                    activeType = $(this).data('type') || null;
                    runQuery(getSearchInput().val(), activeType, 1);
                });

                $(document).on('click', '#searchResults .advance-search-show-more', function () {
                    activeType = $(this).data('type') || null;
                    runQuery(getSearchInput().val(), activeType, $(this).data('page'));
                });

                $(document).on('keydown', function (event) {
                    if (!getSearchModal().hasClass('show')) {
                        return;
                    }

                    const items = getResultItems();

                    if (event.key === 'Enter' && event.target.id === 'advance-search-input-global') {
                        event.preventDefault();
                    }

                    if (!items.length) {
                        return;
                    }

                    if (event.key === 'ArrowDown') {
                        event.preventDefault();
                        activeIndex = activeIndex + 1 >= items.length ? 0 : activeIndex + 1;
                        highlightItem(activeIndex);
                    } else if (event.key === 'ArrowUp') {
                        event.preventDefault();
                        activeIndex = activeIndex <= 0 ? items.length - 1 : activeIndex - 1;
                        highlightItem(activeIndex);
                    } else if (event.key === 'Enter' && activeIndex >= 0 && activeIndex < items.length) {
                        event.preventDefault();
                        openResult($(items[activeIndex]).find('.search-list-item'));
                    }
                });

                $(document).on('mouseenter', '#searchResults .search-item-wrapper', function () {
                    activeIndex = getResultItems().index(this);
                    highlightItem(activeIndex);
                });

                $(document).on('click', '#searchResults .search-list-item', function (event) {
                    if (event.ctrlKey || event.metaKey || event.shiftKey || event.button === 1) {
                        return;
                    }

                    event.preventDefault();
                    openResult($(this));
                });

                $(window).on('pageshow', function () {
                    $('#advanceSearchRecentForm').removeData('submitted');
                });

                getSearchModal().on('shown.bs.modal', function () {
                    const input = getSearchInput();

                    input.trigger('focus');
                    runQuery(input.val(), activeType, 1);
                    activeIndex = input.val().trim() !== '' && getResultItems().length > 0 ? 0 : -1;
                    highlightItem(activeIndex);
                });
            });
        })();
    </script>
@endpush

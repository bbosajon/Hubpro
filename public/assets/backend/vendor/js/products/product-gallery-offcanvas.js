"use strict";

(function () {
    if (window.productGalleryOffcanvasBound) {
        return;
    }
    window.productGalleryOffcanvasBound = true;

    const HOST = '#product-gallery-details-host';
    const COLLAPSED_HEIGHT = 130;
    const CLOSE_CLEANUP_DELAY = 400;
    let isLoadingDetails = false;

    function initSliders($host) {
        $host.find('.product-gallery-item').each(function () {
            const productId = this.id.split('-').pop();

            $(this).find('.easyzoom').each(function () {
                $(this).easyZoom();
            });

            const thumbsSwiper = new Swiper('#offcanvasQuickviewSliderThumb2-' + productId, {
                spaceBetween: 10,
                slidesPerView: 'auto',
                watchSlidesProgress: true,
                navigation: {
                    nextEl: '#offcanvas-swiper-button-next-' + productId,
                    prevEl: '#offcanvas-swiper-button-prev-' + productId,
                },
            });

            new Swiper('#offcanvasQuickviewSlider2-' + productId, {
                slidesPerView: 1,
                spaceBetween: 5,
                loop: false,
                thumbs: {swiper: thumbsSwiper},
            });
        });
    }

    function initExpandableContent($host) {
        $host.find('.view--more').each(function () {
            const viewItem = $(this);
            const initialHeight = viewItem.height();

            if (initialHeight <= COLLAPSED_HEIGHT) {
                return;
            }

            viewItem.addClass('view-more-collapsable');
            const button = viewItem.siblings('.expandable-btn');
            button.removeClass('d-none');
            button.on('click', function () {
                const isExpanded = button.find('.more').hasClass('d-none');

                viewItem.css('height', isExpanded ? COLLAPSED_HEIGHT + 'px' : initialHeight).toggleClass('is-expanded', !isExpanded);
                button.find('.more').toggleClass('d-none', !isExpanded);
                button.find('.less').toggleClass('d-none', isExpanded);
            });
        });
    }

    function initTooltips($host) {
        $host.find('[data-toggle="tooltip"]').tooltip();
    }

    function clearHost($host) {
        $host.find('.swiper-container').each(function () {
            this.swiper?.destroy(true, true);
        });
        $host.find('.easyzoom').each(function () {
            $(this).data('easyZoom')?.teardown();
        });
        $host.find('[data-toggle="tooltip"]').tooltip('dispose');
        $host.empty();
    }

    function loadDetails(url) {
        if (isLoadingDetails) {
            return;
        }

        const $host = $(HOST);
        isLoadingDetails = true;

        $.ajax({url: url, method: 'GET', dataType: 'html'})
            .done(function (html) {
                clearHost($host);
                $host.html(html);
                initSliders($host);
                initTooltips($host);
                $host[0].offsetWidth;
                $host.find('.offcanvas-sidebar').addClass('active');
                window.updateBodyScrollState();
                initExpandableContent($host);
            })
            .fail(function () {
                toastMagic.error($host.data('error-message'));
            })
            .always(function () {
                isLoadingDetails = false;
            });
    }

    $(document).on('click', '.product-gallery-details-trigger', function () {
        loadDetails(this.dataset.url);
    });

    $(document).on('click', HOST + ' [data-dismiss="offcanvas"]', function () {
        window.setTimeout(function () {
            const $host = $(HOST);

            if ($host.find('.offcanvas-sidebar.active').length === 0) {
                clearHost($host);
            }
        }, CLOSE_CLEANUP_DELAY);
    });

    $(document).on('click', HOST + ' .getDownloadFileUsingFileUrl', function () {
        downloadFileUsingFileUrl($(this).data('file-path'));
    });
})();

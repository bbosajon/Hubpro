(function ($) {
    'use strict';

    function isRtl() {
        return $('html').attr('dir') === 'rtl';
    }

    function initTooltips() {
        $('[data-toggle="tooltip"]').each(function () {
            const $tooltip = $(this);

            if (isRtl() && !$tooltip.attr('data-rtl-placement-applied')) {
                const placement = $tooltip.attr('data-placement');

                if (placement === 'right') {
                    $tooltip.attr('data-placement', 'left');
                } else if (placement === 'left') {
                    $tooltip.attr('data-placement', 'right');
                }

                $tooltip.attr('data-rtl-placement-applied', 'true');
            }
        });

        $('[data-toggle="tooltip"]').tooltip();
    }

    function checkNavOverflow() {
        try {
            $('.nav--tab').each(function () {
                const $nav = $(this);
                const $wrapper = $nav.closest('.position-relative');
                const $btnNext = $wrapper.find('.nav--tab__next');
                const $btnPrev = $wrapper.find('.nav--tab__prev');
                const navScrollWidth = $nav[0].scrollWidth;
                const navClientWidth = $nav[0].clientWidth;
                const scrollLeft = Math.abs($nav.scrollLeft());

                if (isRtl()) {
                    const scrollRight = navScrollWidth - navClientWidth - scrollLeft;

                    $btnNext.toggle(scrollRight > 1);
                    $btnPrev.toggle(scrollLeft > 1);
                } else {
                    $btnNext.toggle(
                        navScrollWidth > navClientWidth &&
                        scrollLeft + navClientWidth < navScrollWidth
                    );
                    $btnPrev.toggle(scrollLeft > 1);
                }
            });
        } catch (error) {
            console.error(error);
        }
    }

    function scrollNav($nav, direction) {
        const step = $nav.find('li').outerWidth(true);
        const delta = (isRtl() ? -direction : direction) * step;

        $nav.animate({ scrollLeft: $nav.scrollLeft() + delta }, 300, checkNavOverflow);
    }

    function initNavTabs() {
        $('.nav--tab').each(function () {
            const $nav = $(this);

            if ($nav.data('nav-tab-initialized')) {
                return;
            }

            $nav.data('nav-tab-initialized', true);

            const $activeItem = $nav.find('.nav-link.active');

            if ($activeItem.length) {
                const navRect = $nav[0].getBoundingClientRect();
                const itemRect = $activeItem[0].getBoundingClientRect();

                $nav[0].scrollLeft += itemRect.left - navRect.left - 60;
            }

            $nav.on('scroll', checkNavOverflow);
            $nav.siblings('.nav--tab__next').on('click', function () {
                scrollNav($nav, 1);
            });
            $nav.siblings('.nav--tab__prev').on('click', function () {
                scrollNav($nav, -1);
            });
        });

        checkNavOverflow();
        setTimeout(checkNavOverflow, 100);
    }

    function initLayout() {
        initTooltips();
        initNavTabs();
    }

    window.checkNavOverflow = checkNavOverflow;

    $(window).on('resize', checkNavOverflow);
    $(initLayout);
    document.addEventListener('v2:page-loaded', initLayout);
})(jQuery);

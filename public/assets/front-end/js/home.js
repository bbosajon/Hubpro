"use strict";

updateFlashDealProgressBar();
setInterval(updateFlashDealProgressBar, 10000);

$(document).ready(function () {
    var directionFromSession = $("#direction-from-session").data("value");
    directionFromSession = directionFromSession === 'rtl' ? true : false;

    $(".flash-deal-slider").owlCarousel({
        loop: false,
        autoplay: true,
        center: false,
        margin: 10,
        nav: true,
        navText:
            directionFromSession === "rtl"
                ? [
                      "<i class='czi-arrow-right'></i>",
                      "<i class='czi-arrow-left'></i>",
                  ]
                : [
                      "<i class='czi-arrow-left'></i>",
                      "<i class='czi-arrow-right'></i>",
                  ],
        dots: false,
        autoplayHoverPause: true,
        rtl: directionFromSession === "rtl",
        ltr: directionFromSession === "ltr",
        responsive: {
            0: {
                items: 1.1,
            },
            360: {
                items: 1.2,
            },
            375: {
                items: 1.4,
            },
            480: {
                items: 1.8,
            },
            576: {
                items: 2,
            },
            768: {
                items: 3,
            },
            992: {
                items: 4,
            },
            1200: {
                items: 4,
            },
        },
    });

    $(".flash-deal-slider-mobile").each(function () {
        let totalItems = $(this).children().length;
        $(this).owlCarousel({
            autoplay: totalItems > 1,
            center: false,
            margin: 10,
            nav: true,
            navText:
                directionFromSession === "rtl"
                    ? [
                          "<i class='czi-arrow-right'></i>",
                          "<i class='czi-arrow-left'></i>",
                      ]
                    : [
                          "<i class='czi-arrow-left'></i>",
                          "<i class='czi-arrow-right'></i>",
                      ],
            dots: false,
            autoplayHoverPause: true,
            rtl: directionFromSession === "rtl",
            ltr: directionFromSession === "ltr",
            responsive: {
                0: {
                    items: 1.1,
                    loop: totalItems > 1.1,
                },
                360: {
                    items: 1.2,
                    loop: totalItems > 1.2,
                },
                375: {
                    items: 1.4,
                    loop: totalItems > 1.4,
                },
                480: {
                    items: 1.8,
                    loop: totalItems > 1.8,
                },
                576: {
                    items: 2,
                    loop: totalItems > 2,
                },
                768: {
                    items: 3,
                    loop: totalItems > 3,
                },
                992: {
                    items: 4,
                    loop: totalItems > 4,
                },
                1200: {
                    items: 4,
                    loop: totalItems > 4,
                },
            },
        });
    });


    $(".featured_products_listSlide").each(function(){
        let maxItems = $(this).data('slide-items');
        $(this).owlCarousel({
            autoplay: true,
            margin: 20,
            nav: true,
            navText:
            directionFromSession === "rtl"
                ? [
                      "<i class='czi-arrow-right'></i>",
                      "<i class='czi-arrow-left'></i>",
                  ]
                : [
                      "<i class='czi-arrow-left'></i>",
                      "<i class='czi-arrow-right'></i>",
                  ],
        dots: false,
        autoplayHoverPause: true,
        rtl: directionFromSession === "rtl",
        ltr: directionFromSession === "ltr",

            responsive: {
                0: {
                    items: 1,
                    loop: maxItems > 1
                },
                360: {
                    items: 1.02,
                    loop: maxItems > 1.02
                },
                375: {
                    items: 1.02,
                    loop: maxItems > 1.02
                },
                540: {
                    items: 2,
                    loop: maxItems > 2
                },
                576: {
                    items: 2,
                    loop: maxItems > 2
                },
                768: {
                    items: 3,
                    loop: maxItems > 3
                },
                992: {
                    items: 4,
                    loop: maxItems > 4
                },
                1200: {
                    items: 6,
                    loop: maxItems > 6
                },
            },
        });
    })

    $(".auction_products_listSlide").each(function () {

        let $slider = $(this);

        let totalItems = Number($slider.data("slide-items"));

        $slider.owlCarousel({

            autoplay: totalItems > 1,
            autoplayTimeout: 3000,
            autoplaySpeed: 1000,
            autoplayHoverPause: true,

            smartSpeed: 800,
            navSpeed: 800,

            margin: 20,

            nav: true,
            dots: false,

            rtl: directionFromSession === "rtl",

            slideBy: 1,

            mouseDrag: true,
            touchDrag: true,
            pullDrag: true,

            stagePadding: 0,
            rewind: false,

            navText:
                directionFromSession === "rtl"
                    ? [
                        "<i class='czi-arrow-right'></i>",
                        "<i class='czi-arrow-left'></i>",
                    ]
                    : [
                        "<i class='czi-arrow-left'></i>",
                        "<i class='czi-arrow-right'></i>",
                    ],

            responsive: {

                0: {
                    margin: 10,
                    items: 1.2,
                    loop: totalItems > 1
                },

                360: {
                    margin: 10,
                    items: 1.2,
                    loop: totalItems > 1
                },

                375: {
                    margin: 10,
                    items: 1.2,
                    loop: totalItems > 1
                },

                540: {
                    margin: 10,
                    items: totalItems <= 2 ? 1.2 : 2,
                    loop: totalItems > 2
                },

                576: {
                    items: totalItems <= 2 ? 1.5 : 2,
                    loop: totalItems > 2
                },

                768: {
                    items: totalItems <= 3 ? 2 : 3,
                    loop: totalItems > 3
                },

                992: {
                    items: totalItems <= 4 ? 3 : 4,
                    loop: totalItems > 4
                },

                1200: {
                    items: totalItems <= 6 ? 5 : 5.1,
                    loop: totalItems > 6
                }
            },

            onInitialized: updateNav,
            onTranslated: updateNav,
            onResized: updateNav
        });

        function updateNav(event) {

            let owl = event.relatedTarget;

            if (!owl) return;

            let total = owl.items().length;
            let visible = owl.settings.items;

            if (total <= Math.ceil(visible)) {
                $slider.find(".owl-nav").hide();
            } else {
                $slider.find(".owl-nav").show();
            }
        }
    });


    $(".new-arrivals-product").each(function(){
        let maxItems = $(this).data('slide-items');
        $(this).owlCarousel({
            autoplay: true,
            margin: 20,
            nav: true,
            navText:
                directionFromSession === "rtl"
                    ? [
                        "<i class='czi-arrow-right'></i>",
                        "<i class='czi-arrow-left'></i>",
                    ]
                    : [
                        "<i class='czi-arrow-left'></i>",
                        "<i class='czi-arrow-right'></i>",
                    ],
            dots: false,
            autoplayHoverPause: true,
            rtl: directionFromSession === "rtl",

            responsive: {
                0: {
                    items: 1,
                    loop: maxItems > 1
                },
                360: {
                    items: 1.02,
                    loop: maxItems > 1.02
                },
                375: {
                    items: 1.02,
                    loop: maxItems > 1.02
                },
                540: {
                    items: 2,
                    loop: maxItems > 2
                },
                576: {
                    items: 2,
                    loop: maxItems > 2
                },
                768: {
                    items: 2,
                    loop: maxItems > 2
                },
                992: {
                    items: 2,
                    loop: maxItems > 2
                },
                1200: {
                    items: 4,
                    loop: maxItems > 4
                },
                1400: {
                    items: 4,
                    loop: maxItems > 4
                },
            },
        });
    })

    const CATEGORY_SLIDER_DESKTOP_QUERY = window.matchMedia("(min-width: 576px)");
    const HOME_CATEGORY_SECTIONS_ROOT_MARGIN = "200% 0px";
    const HOME_CATEGORY_SECTIONS_MAX_REQUESTS = 2;
    const HOME_CATEGORY_SECTIONS_STATE = "data-home-category-sections-state";
    const HOME_CATEGORY_SECTIONS_PAGE = "data-home-category-sections-page";
    const categorySliderAutoplayObserver = createCategorySliderAutoplayObserver();
    let $pendingCategorySliders = $();

    function createCategorySliderAutoplayObserver() {
        if (!("IntersectionObserver" in window)) {
            return null;
        }

        return new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                $(entry.target).trigger(entry.isIntersecting ? "play.owl.autoplay" : "stop.owl.autoplay");
            });
        });
    }

    function initCategoryWiseProductSliders($sliders) {
        if (!CATEGORY_SLIDER_DESKTOP_QUERY.matches) {
            $pendingCategorySliders = $pendingCategorySliders.add($sliders);
            return;
        }

        $sliders.each(function () {
            let maxItems = $(this).data('slide-items');
            $(this).owlCarousel({
                autoplay: true,
                margin: 20,
                nav: true,
                navText:
                    directionFromSession === "rtl"
                        ? [
                              "<i class='czi-arrow-right'></i>",
                              "<i class='czi-arrow-left'></i>",
                          ]
                        : [
                              "<i class='czi-arrow-left'></i>",
                              "<i class='czi-arrow-right'></i>",
                          ],
                dots: false,
                autoplayHoverPause: true,
                rtl: directionFromSession === "rtl",
                responsive: {
                    0: {
                        items: 1.2,
                        loop: maxItems > 1.2
                    },
                    375: {
                        items: 1.4,
                        loop: maxItems > 1.4
                    },
                    425: {
                        items: 2,
                        loop: maxItems > 2
                    },
                    576: {
                        items: 3,
                        loop: maxItems > 3
                    },
                    768: {
                        items: 4,
                        loop: maxItems > 4
                    },
                    992: {
                        items: 5,
                        loop: maxItems > 5
                    },
                    1200: {
                        items: 5,
                        loop: maxItems > 5
                    },
                },
                onInitialized: checkNavigationButtons,
            });
            categorySliderAutoplayObserver?.observe(this);
        });
    }

    CATEGORY_SLIDER_DESKTOP_QUERY.addEventListener("change", function (event) {
        if (!event.matches || $pendingCategorySliders.length === 0) {
            return;
        }

        const $sliders = $pendingCategorySliders;
        $pendingCategorySliders = $();
        initCategoryWiseProductSliders($sliders);
    });

    function checkNavigationButtons(event) {
        var itemCount = event.item.count;
        let owlNav = $(event.target).find(".owl-nav");
        itemCount > 1 ? owlNav.show() : owlNav.hide();
    }

    function bindCategoryWiseProductCards($sections) {
        $sections.find(".stopPropagation").on("click", function (event) {
            event.stopPropagation();
        });
        $sections.find(".clickable").on("click", function () {
            window.location = $(this).find("a").attr("href");
            return false;
        });
        $sections.find(".action-product-quick-view").off("click.quickView").on("click.quickView", function () {
            productQuickView($(this).data("product-id"));
        });
        if ($.fn.tooltip) {
            $sections.find('[data-toggle="tooltip"]').tooltip();
        }
    }

    function setupHomeCategorySections(container) {
        const url = container.getAttribute("data-home-category-sections-url");
        const groups = Array.from(container.querySelectorAll("[" + HOME_CATEGORY_SECTIONS_PAGE + "]"));
        const queue = [];
        let activeRequests = 0;

        if (!url || groups.length === 0) {
            return;
        }

        const observer = "IntersectionObserver" in window
            ? new IntersectionObserver(function (entries) {
                entries.filter((entry) => entry.isIntersecting).forEach(function (entry) {
                    requestGroup(entry.target, true);
                });
            }, {rootMargin: HOME_CATEGORY_SECTIONS_ROOT_MARGIN})
            : null;

        function requestGroup(group, shouldPrefetchNext) {
            if (!group.isConnected || group.hasAttribute(HOME_CATEGORY_SECTIONS_STATE)) {
                return;
            }

            group.setAttribute(HOME_CATEGORY_SECTIONS_STATE, "queued");
            queue.push({group: group, shouldPrefetchNext: shouldPrefetchNext});
            loadQueuedGroups();
        }

        function loadQueuedGroups() {
            while (activeRequests < HOME_CATEGORY_SECTIONS_MAX_REQUESTS && queue.length > 0) {
                loadGroup(queue.shift());
            }
        }

        function loadGroup(item) {
            activeRequests++;
            item.group.setAttribute(HOME_CATEGORY_SECTIONS_STATE, "loading");
            $.get({
                url: url,
                data: {page: parseInt(item.group.getAttribute(HOME_CATEGORY_SECTIONS_PAGE), 10)},
                dataType: "json",
                success: function (response) {
                    replaceGroup(item.group, response, item.shouldPrefetchNext);
                },
                error: function () {
                    showRetry(item.group);
                },
                complete: function () {
                    activeRequests--;
                    loadQueuedGroups();
                },
            });
        }

        function replaceGroup(group, response, shouldPrefetchNext) {
            const nextGroup = getNextGroup(group, response);
            const $sections = $($.parseHTML(response?.html ?? "")).filter(function () {
                return this.nodeType === Node.ELEMENT_NODE;
            });

            observer?.unobserve(group);
            $(group).replaceWith($sections);
            initCategoryWiseProductSliders($sections.find(".category-wise-product-slider"));
            bindCategoryWiseProductCards($sections);
            if (typeof window.inlineSvgImages === "function") {
                window.inlineSvgImages($sections);
            }

            if (nextGroup !== null && (shouldPrefetchNext || observer === null)) {
                requestGroup(nextGroup, observer === null);
            }
        }

        function getNextGroup(group, response) {
            const nextGroup = groups[groups.indexOf(group) + 1] ?? null;

            if (nextGroup !== null || !Number.isInteger(response?.next_page)) {
                return nextGroup;
            }

            return appendGroup(response.next_page);
        }

        function appendGroup(page) {
            const group = document.createElement("div");

            group.className = "d-flex flex-column gap-20";
            group.setAttribute(HOME_CATEGORY_SECTIONS_PAGE, page);
            container.appendChild(group);
            groups.push(group);
            observer?.observe(group);

            return group;
        }

        function showRetry(group) {
            const retry = group.querySelector("[data-home-category-sections-retry]");

            if (retry === null) {
                group.remove();
                return;
            }

            group.setAttribute(HOME_CATEGORY_SECTIONS_STATE, "failed");
            group.querySelectorAll("[data-home-category-skeleton]").forEach((skeleton) => skeleton.remove());
            retry.classList.remove("d-none");
        }

        $(container).on("click", "[data-home-category-sections-load-more]", function () {
            const group = this.closest("[" + HOME_CATEGORY_SECTIONS_PAGE + "]");

            this.closest("[data-home-category-sections-retry]").classList.add("d-none");
            group.removeAttribute(HOME_CATEGORY_SECTIONS_STATE);
            requestGroup(group, true);
        });

        if (observer === null) {
            requestGroup(groups[0], true);
            return;
        }

        groups.forEach((group) => observer.observe(group));
    }

    initCategoryWiseProductSliders($(".category-wise-product-slider"));
    document.querySelectorAll("[data-home-category-sections-url]").forEach(setupHomeCategorySections);

    let isLoopHeroSlider = $(".hero-slider").data('loop')?.toString() === '1';

    $(".hero-slider").owlCarousel({
        loop: isLoopHeroSlider,
        autoplay: isLoopHeroSlider,
        margin: 20,
        nav: isLoopHeroSlider,
        navText:
            directionFromSession === "rtl"
                ? [
                      "<i class='czi-arrow-right'></i>",
                      "<i class='czi-arrow-left'></i>",
                  ]
                : [
                      "<i class='czi-arrow-left'></i>",
                      "<i class='czi-arrow-right'></i>",
                  ],
        dots: isLoopHeroSlider,
        autoplayHoverPause: isLoopHeroSlider,
        autoplaySpeed: 1500,
        slideTransition: "linear",
        items: 1,
        rtl: directionFromSession === "rtl",
        ltr: directionFromSession === "ltr",
    });

    let isLoopMainSectionBannerSlider = $(".main-section-banner-slider").data('loop')?.toString() === '1';

    $(".main-section-banner-slider").owlCarousel({
        loop: isLoopMainSectionBannerSlider,
        autoplay: isLoopMainSectionBannerSlider,
        margin: 20,
        nav: false,
        dots: isLoopMainSectionBannerSlider,
        autoplayHoverPause: isLoopMainSectionBannerSlider,
        autoplaySpeed: 1500,
        items: 1,
        rtl: directionFromSession === "rtl",
    });


    $(".brands-slider").each(function(){
        let maxItems = $(this).data('slide-items');
        $(this).owlCarousel({
            autoplay: true,
            margin: 20,
            nav: true,
            navText:
            directionFromSession === "rtl"
                ? [
                      "<i class='czi-arrow-right'></i>",
                      "<i class='czi-arrow-left'></i>",
                  ]
                : [
                      "<i class='czi-arrow-left'></i>",
                      "<i class='czi-arrow-right'></i>",
                  ],
            dots: false,
            rtl: directionFromSession === "rtl",
            ltr: directionFromSession === "ltr",
            autoplayHoverPause: true,

            responsive: {
                0: {
                    items: 4,
                    loop: maxItems > 4
                },
                360: {
                    items: 5,
                    loop: maxItems > 5
                },
                576: {
                    items: 6,
                    loop: maxItems > 6
                },
                768: {
                    items: 7,
                    loop: maxItems > 7
                },
                992: {
                    items: 9,
                    loop: maxItems > 9
                },
                1200: {
                    items: 11,
                    loop: maxItems > 11
                },
                1400: {
                    items: 12,
                    loop: maxItems > 12
                },
            },
        });
    })

    $(".footer-banner-slider").owlCarousel({
        loop: true,
        autoplay: true,
        margin: 10,
        nav: false,
        rtl: directionFromSession === "rtl",
        ltr: directionFromSession === "ltr",
        autoplayHoverPause: true,
        items: 1,
    });

    $("#category-slider, #top-seller-slider").owlCarousel({
        loop: false,
        autoplay: true,
        margin: 20,
        nav: false,
        dots: true,
        autoplayHoverPause: true,
        rtl: directionFromSession === "rtl",
        ltr: directionFromSession === "ltr",
        responsive: {
            0: {
                items: 2,
            },
            360: {
                items: 3,
            },
            375: {
                items: 3,
            },
            540: {
                items: 4,
            },
            576: {
                items: 5,
            },
            768: {
                items: 6,
            },
            992: {
                items: 8,
            },
            1200: {
                items: 10,
            },
            1400: {
                items: 11,
            },
        },
    });

    $(".categories--slider").owlCarousel({
        loop: false,
        autoplay: true,
        margin: 20,
        nav: false,
        dots: false,
        autoplayHoverPause: true,
        rtl: directionFromSession === "rtl",
        ltr: directionFromSession === "ltr",
        responsive: {
            0: {
                items: 3,
            },
            540: {
                items: 4,
            },
            576: {
                items: 5,
            },
            768: {
                items: 6,
            },
            992: {
                items: 8,
            },
            1200: {
                items: 10,
            },
            1400: {
                items: 11,
            },
        },
    });

    const othersStore = $(".others-store-slider").owlCarousel({
        responsiveClass: true,
        nav: false,
        dots: false,
        loop: true,
        autoplay: true,
        autoplayTimeout: 5000,
        autoplayHoverPause: true,
        smartSpeed: 600,
        rtl: directionFromSession === "rtl",
        ltr: directionFromSession === "ltr",
        responsive: {
            0: {
                items: 1.3,
                margin: 10,
            },
            480: {
                items: 2,
                margin: 26,
            },
            768: {
                items: 2,
                margin: 26,
            },
            992: {
                items: 3,
                margin: 26,
            },
            1200: {
                items: 4,
                margin: 26,
            },
        },
    });

    $(".store-next").on("click", function () {
        othersStore.trigger("next.owl.carousel", [600]);
    });

    $(".store-prev").on("click", function () {
        othersStore.trigger("prev.owl.carousel", [600]);
    });
});

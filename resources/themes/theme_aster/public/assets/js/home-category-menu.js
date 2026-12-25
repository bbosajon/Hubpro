"use strict";

(function ($) {
    const SLIDE_SELECTOR = ".swiper-slide";
    const DUPLICATE_SLIDE_CLASS = "swiper-slide-duplicate";

    function getBranchUrl(panel) {
        const url = panel.closest("[data-menu-branch-url]").attr("data-menu-branch-url");

        return url ? url + (url.indexOf("?") === -1 ? "?" : "&") + $.param({id: panel.attr("data-category-id")}) : null;
    }

    function loadMenuBranch(panel) {
        const url = panel.length ? getBranchUrl(panel) : null;

        if (!url || panel.attr("data-branch-state")) {
            return;
        }

        panel.attr("data-branch-state", "loading");
        $.get({
            url: url,
            dataType: "json",
            success: function (response) {
                panel.html(response?.html ?? "");
                panel.attr("data-branch-state", "loaded");
            },
            error: function () {
                panel.removeAttr("data-branch-state");
            },
        });
    }

    $(document).on("mouseenter focusin touchstart", "[data-menu-branch-url] > li", function () {
        loadMenuBranch($(this).children("[data-category-id]"));
    });

    function getRealSlides(slider) {
        return Array.from(slider.querySelectorAll(".swiper-wrapper > " + SLIDE_SELECTOR))
            .filter((slide) => !slide.classList.contains(DUPLICATE_SLIDE_CLASS));
    }

    function equalizeSlideHeights(slider) {
        const slides = Array.from(slider.querySelectorAll(".swiper-wrapper > " + SLIDE_SELECTOR));
        const minHeight = slides.reduce((height, slide) => Math.max(height, slide.clientHeight), 0);

        slides.forEach((slide) => {
            slide.style.minHeight = minHeight + "px";
        });
    }

    function insertSlides(slider, index, slides) {
        if (slider.swiper) {
            slider.swiper.addSlide(index, slides);
        } else {
            const wrapper = slider.querySelector(".swiper-wrapper");
            const anchor = getRealSlides(slider)[index] ?? null;
            slides.forEach((slide) => wrapper.insertBefore(slide, anchor));
        }

        equalizeSlideHeights(slider);
    }

    function setupFindWhatYouNeed(container) {
        const url = container.getAttribute("data-find-what-you-need-url");
        const lastPage = parseInt(container.getAttribute("data-find-what-you-need-last-page"), 10) || 1;
        const sliders = Array.from(container.querySelectorAll("[data-find-what-you-need-slides]"));

        if (!url || lastPage <= 1 || sliders.length === 0) {
            return;
        }

        const state = {headPage: 1, tailPage: lastPage + 1, isLoading: false, wanted: {head: false, tail: false}};
        const headSlides = {};
        const pageSlides = {};

        sliders.forEach((slider) => {
            const key = slider.getAttribute("data-find-what-you-need-slides");
            headSlides[key] = getRealSlides(slider).length;
            pageSlides[key] = headSlides[key];
        });

        function hasGap() {
            return state.headPage + 1 < state.tailPage;
        }

        function insertPage(response, side) {
            sliders.forEach((slider) => {
                const key = slider.getAttribute("data-find-what-you-need-slides");
                const slides = $($.parseHTML(response?.[key] ?? "")).filter(SLIDE_SELECTOR).toArray();

                insertSlides(slider, headSlides[key], slides);

                if (side === "head") {
                    headSlides[key] += slides.length;
                }
            });

            if (side === "head") {
                state.headPage += 1;
            } else {
                state.tailPage -= 1;
            }
        }

        function loadWantedPage() {
            if (state.isLoading || !hasGap()) {
                return;
            }

            const side = state.wanted.tail ? "tail" : (state.wanted.head ? "head" : null);

            if (side === null) {
                return;
            }

            state.wanted[side] = false;
            state.isLoading = true;
            $.get({
                url: url,
                data: {page: side === "head" ? state.headPage + 1 : state.tailPage - 1},
                dataType: "json",
                success: (response) => insertPage(response, side),
                complete: () => {
                    state.isLoading = false;
                    loadWantedPage();
                },
            });
        }

        function want(side) {
            state.wanted[side] = true;
            loadWantedPage();
        }

        function watchSlider(slider) {
            const key = slider.getAttribute("data-find-what-you-need-slides");

            slider.swiper?.on("slideChange", function () {
                if (!hasGap()) {
                    return;
                }

                const realIndex = this.realIndex;

                if (realIndex < headSlides[key] && realIndex >= headSlides[key] - pageSlides[key]) {
                    want("head");
                } else if (realIndex >= headSlides[key] && realIndex < headSlides[key] + pageSlides[key]) {
                    want("tail");
                }
            });
        }

        let isStarted = false;

        function start() {
            if (isStarted) {
                return;
            }

            isStarted = true;
            sliders.forEach(watchSlider);
            want("tail");
            want("head");
        }

        $(container).closest(".card").one("mouseenter touchstart focusin", start);

        if (!("IntersectionObserver" in window)) {
            $(window).on("load", start);

            return;
        }

        const observer = new IntersectionObserver((entries) => {
            if (entries.some((entry) => entry.isIntersecting)) {
                observer.disconnect();
                start();
            }
        }, {rootMargin: "300px 0px"});

        $(window).on("load", () => observer.observe(container));
    }

    const HOME_CATEGORY_SECTIONS_ROOT_MARGIN = "200% 0px";
    const HOME_CATEGORY_SECTIONS_MAX_REQUESTS = 2;
    const HOME_CATEGORY_SECTIONS_STATE = "data-home-category-sections-state";
    const HOME_CATEGORY_SECTIONS_PAGE = "data-home-category-sections-page";

    function initInsertedSections(sections) {
        if (typeof window.initThemeContent === "function") {
            window.initThemeContent(sections);
        }

        if (typeof renderProductCardIconFunctionality === "function") {
            renderProductCardIconFunctionality();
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
            ? new IntersectionObserver((entries) => {
                entries.filter((entry) => entry.isIntersecting).forEach((entry) => requestGroup(entry.target, true));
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
                success: (response) => replaceGroup(item.group, response, item.shouldPrefetchNext),
                error: () => showRetry(item.group),
                complete: () => {
                    activeRequests--;
                    loadQueuedGroups();
                },
            });
        }

        function replaceGroup(group, response, shouldPrefetchNext) {
            const nextGroup = getNextGroup(group, response);
            const sections = $($.parseHTML(response?.html ?? "")).filter((index, node) => node.nodeType === Node.ELEMENT_NODE);

            observer?.unobserve(group);
            $(group).replaceWith(sections);
            initInsertedSections(sections);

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

            group.className = "d-flex flex-column gap-3";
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

    $(function () {
        document.querySelectorAll("[data-find-what-you-need-url]").forEach(setupFindWhatYouNeed);
        document.querySelectorAll("[data-home-category-sections-url]").forEach(setupHomeCategorySections);
    });
})(jQuery);

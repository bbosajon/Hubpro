"use strict";

(function ($) {
    const SEARCH_DELAY = 300;

    function appendQuery(url, params) {
        return url + (url.indexOf('?') === -1 ? '?' : '&') + $.param(params);
    }

    function toggleCategoryAccordion(element) {
        if (element.hasClass("open")) {
            element.removeClass("open");
            element.find(".menu--caret-accordion").removeClass("open");
            element.find(".card-body").slideUp(300, "swing");
            return;
        }
        element.addClass("open");
        element.children(".card-body").slideDown(300, "swing");
        element.siblings(".menu--caret-accordion").children(".card-body").slideUp(300, "swing");
        element.siblings(".menu--caret-accordion").removeClass("open");
        element.siblings(".menu--caret-accordion").find(".menu--caret-accordion").removeClass("open");
        element.siblings(".menu--caret-accordion").find(".card-body").slideUp(300, "swing");
    }

    function bindInjectedElements(scope) {
        scope.find(".get-view-by-onclick").on("click", function () {
            location.href = $(this).data("link");
        });
        scope.find(".menu--caret").on("click", function () {
            toggleCategoryAccordion($(this).closest(".menu--caret-accordion"));
        });
    }

    function loadCategoryChildren(accordion) {
        const body = accordion.children(".card-body");
        const childrenUrl = accordion.closest("[data-children-url]").attr("data-children-url");

        if (!childrenUrl || body.attr("data-children-loaded") !== "0") {
            return;
        }

        body.attr("data-children-loaded", "1");
        $.get({
            url: appendQuery(childrenUrl, {parent_id: accordion.attr("data-category-id")}),
            dataType: "json",
            success: function (response) {
                const children = $(response?.html ?? "");
                body.html(children);
                bindInjectedElements(body);
            },
            error: function () {
                body.attr("data-children-loaded", "0");
            },
        });
    }

    $(document).on("click", ".product-categories-list .menu--caret", function () {
        loadCategoryChildren($(this).closest(".menu--caret-accordion"));
    });

    function optionItems(list) {
        return list.find("ul.brand");
    }

    function insertOptions(list, html) {
        const items = $(html).filter("[data-option-id]");
        const sentinel = list.find(".filter-option-sentinel");

        items.each(function () {
            const existing = list.find('[data-option-id="' + $(this).attr("data-option-id") + '"]');
            sentinel.before(existing.length ? existing : this);
        });

        return items.filter(function () {
            return $.contains(document.documentElement, this);
        });
    }

    function loadOptions(list, replace) {
        const moreUrl = list.attr("data-more-url");

        if (!moreUrl || list.data("loading")) {
            return;
        }

        const search = list.data("search") ?? "";
        const offset = replace ? 0 : parseInt(list.attr("data-next-offset"), 10) || 0;
        const params = {offset: offset};

        if (search !== "") {
            params.search = search;
        }

        list.data("loading", true);
        $.get({
            url: appendQuery(moreUrl, params),
            dataType: "json",
            success: function (response) {
                if ((list.data("search") ?? "") !== search) {
                    return;
                }
                if (replace) {
                    optionItems(list).remove();
                }
                bindInjectedElements(insertOptions(list, response?.html ?? ""));
                list.attr("data-next-offset", response?.next_offset ?? offset);
                list.attr("data-has-more", response?.has_more ? "1" : "0");
                list.closest(".search-product-attribute-container").find(".no-data-found").toggle(optionItems(list).length === 0);
            },
            complete: function () {
                list.data("loading", false);
            },
        });
    }

    $("[data-filter-option-list]").each(function () {
        const list = $(this);
        const sentinel = list.find(".filter-option-sentinel")[0];

        list.data("is-complete", list.attr("data-has-more") !== "1");
        list.data("initial-state", {
            html: optionItems(list).clone(true),
            offset: list.attr("data-next-offset"),
            hasMore: list.attr("data-has-more"),
        });

        if (!sentinel || !("IntersectionObserver" in window)) {
            return;
        }

        new IntersectionObserver(function (entries) {
            if (entries.some((entry) => entry.isIntersecting) && list.attr("data-has-more") === "1") {
                loadOptions(list, false);
            }
        }).observe(sentinel);
    });

    let searchTimer = null;

    $(".search-product-attribute").on("keyup", function () {
        const list = $(this).closest(".search-product-attribute-container").find("[data-filter-option-list]");
        const value = this.value.toLowerCase().trim();

        if (list.length === 0 || list.data("is-complete")) {
            return;
        }

        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () {
            if (value === (list.data("search") ?? "")) {
                return;
            }

            list.data("search", value);

            if (value === "") {
                const initialState = list.data("initial-state");
                optionItems(list).remove();
                list.find(".filter-option-sentinel").before(initialState.html.clone(true));
                list.attr("data-next-offset", initialState.offset);
                list.attr("data-has-more", initialState.hasMore);
                list.closest(".search-product-attribute-container").find(".no-data-found").hide();
                return;
            }

            list.data("loading", false);
            loadOptions(list, true);
        }, SEARCH_DELAY);
    });
})(jQuery);

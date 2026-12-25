"use strict";

(function ($) {
    function appendQuery(url, params) {
        return url + (url.indexOf('?') === -1 ? '?' : '&') + $.param(params);
    }

    function bindCategoryToggle(item) {
        const subgroup = item.children(".categories-form-subgroup");
        const input = item.children(".categories-form-check-inner").find("input");

        if (!input.is(":checked")) {
            subgroup.hide();
        }

        input.on("change", function () {
            if (input.is(":checked")) {
                subgroup.slideDown(300);
            } else {
                subgroup.slideUp(300);
                subgroup.find("input").prop("checked", false);
            }
        });
    }

    function loadCategoryChildren(item) {
        const subgroup = item.children(".categories-form-subgroup");
        const childrenUrl = item.closest("[data-children-url]").attr("data-children-url");

        if (!childrenUrl || subgroup.attr("data-children-loaded") !== "0") {
            return;
        }

        subgroup.attr("data-children-loaded", "1");
        $.get({
            url: appendQuery(childrenUrl, {parent_id: item.attr("data-category-id")}),
            dataType: "json",
            success: function (response) {
                subgroup.html(response?.html ?? "");
                subgroup.children(".categories-form-check").each(function () {
                    bindCategoryToggle($(this));
                });
            },
            error: function () {
                subgroup.attr("data-children-loaded", "0");
            },
        });
    }

    $(document).on("change", ".products-aside-categories-list .categories-form-check-inner input", function () {
        if ($(this).is(":checked")) {
            loadCategoryChildren($(this).closest(".categories-form-check"));
        }
    });

    function insertOptions(list, html) {
        const sentinel = list.find(".filter-option-sentinel");

        $(html).filter("[data-option-id]").each(function () {
            const existing = list.find('[data-option-id="' + $(this).attr("data-option-id") + '"]');
            sentinel.before(existing.length ? existing : this);
        });
    }

    function loadOptions(list) {
        const moreUrl = list.attr("data-more-url");

        if (!moreUrl || list.data("loading")) {
            return;
        }

        const offset = parseInt(list.attr("data-next-offset"), 10) || 0;

        list.data("loading", true);
        $.get({
            url: appendQuery(moreUrl, {offset: offset}),
            dataType: "json",
            success: function (response) {
                insertOptions(list, response?.html ?? "");
                list.attr("data-next-offset", response?.next_offset ?? offset);
                list.attr("data-has-more", response?.has_more ? "1" : "0");
            },
            complete: function () {
                list.data("loading", false);
            },
        });
    }

    $("[data-filter-option-list]").each(function () {
        const list = $(this);
        const sentinel = list.find(".filter-option-sentinel")[0];

        if (!sentinel || !("IntersectionObserver" in window)) {
            return;
        }

        new IntersectionObserver(function (entries) {
            if (entries.some((entry) => entry.isIntersecting) && list.attr("data-has-more") === "1") {
                loadOptions(list);
            }
        }).observe(sentinel);
    });
})(jQuery);

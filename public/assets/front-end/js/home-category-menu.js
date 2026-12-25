"use strict";

(function ($) {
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
})(jQuery);

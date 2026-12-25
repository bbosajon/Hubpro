"use strict";
$(document).ready(function () {
    const filterDropdown = $(".transaction-filter_dropdown");
    const filterCloseBtn = $("#filterCloseBtn");
    const filterSubmitBtn = $("#filterSubmitBtn");
    const dropdownToggle = $("#transactionFilterBtn");

    filterDropdown.on("click", function (e) {
        e.stopPropagation();
    });

    filterCloseBtn.add(filterSubmitBtn).on("click", function (e) {
        e.stopPropagation();
        dropdownToggle.dropdown("toggle");
    });

    dropdownToggle.closest(".dropdown").on("hide.bs.dropdown", function (e) {
        const clickEvent = e.clickEvent;
        if (!clickEvent) {
            return;
        }
        const path = clickEvent.composedPath ? clickEvent.composedPath() : [];
        const clickedInsidePicker = path.some(function (node) {
            return node.classList && node.classList.contains("daterangepicker");
        });
        if (clickedInsidePicker) {
            e.preventDefault();
        }
    });

    $(".transaction_filter_by label").on("click", function () {
        $(".transaction_filter_by label")
            .removeClass("btn-primary")
            .addClass("btn-outline-secondary");
        $(this)
            .removeClass("btn-outline-secondary")
            .addClass("btn-primary");
    });
    $('input[name="transaction_range"]').daterangepicker({
        autoUpdateInput: false,
        locale: {
            format: "DD/MM/YYYY",
        },
    });

    $('input[name="transaction_range"]').on(
        "apply.daterangepicker",
        function (ev, picker) {
            $(this).val(
                picker.startDate.format("DD/MM/YYYY") +
                    " - " +
                    picker.endDate.format("DD/MM/YYYY")
            );
        }
    );

    $('input[name="transaction_range"]').on(
        "cancel.daterangepicker",
        function (ev, picker) {
            $(this).val("");
        }
    );
    $(".transaction_earn_by input[type='checkbox']").on("change", function () {
        const checkbox = $(this);
        const link = checkbox.siblings("a");

        if (checkbox.is(":checked")) {
            checkbox.removeClass("border-dark");
            link.addClass("text--primary");
        } else {
            checkbox.addClass("border-dark");
            link.removeClass("text--primary");
        }
    });
});

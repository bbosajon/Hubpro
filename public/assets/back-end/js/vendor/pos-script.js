"use strict";

const posPath = new URL($("#route-vendor-pos-index").data("url"), window.location.href).pathname.replace(/\/$/, "");
let elementViewAllHoldOrdersSearch = $(".view_all_hold_orders_search");
let getYesWord = $("#message-yes-word").data("text");
let getNoWord = $("#message-no-word").data("text");
let messageAreYouSure = $("#message-are-you-sure").data("text");
const productSearchDelay = 250;
const sessionExpiredReloadDelay = 2000;
const cartQuantityMaxFallback = 1000;
const adjustmentNoticeDelay = 500;
let productSearchTimer = null;
let productSearchRequest = null;

function isPosRequest(settings) {
    const path = new URL(settings.url, window.location.href).pathname;
    return path === posPath || path.startsWith(posPath + "/");
}

function getFirstValidationMessage(response) {
    const errors = response?.errors;
    if (Array.isArray(errors)) {
        return errors[0]?.message ?? null;
    }
    if (errors && typeof errors === "object") {
        return Object.values(errors).flat()[0] ?? null;
    }
    return response?.message ?? null;
}

function getRequestErrorMessage(xhr) {
    const response = xhr.responseJSON;
    const fallbackMessage = $("#message-something-went-wrong").data("text");
    if (xhr.status === 422) {
        return getFirstValidationMessage(response) ?? fallbackMessage;
    }
    if (response?.status === "error" && response?.message) {
        return response.message;
    }
    return fallbackMessage;
}

$(document).ajaxError(function (event, xhr, settings) {
    if (xhr.statusText === "abort" || !isPosRequest(settings)) {
        return;
    }
    $("#loading").stop(true, true).fadeOut();
    if (xhr.status === 419) {
        toastMagic.error($("#message-session-expired").data("text"));
        setTimeout(() => window.location.reload(), sessionExpiredReloadDelay);
        return;
    }
    toastMagic.error(getRequestErrorMessage(xhr));
});

function toastAdjustmentNotices(data) {
    (data?.adjustmentNotices ?? []).forEach(function (notice, index) {
        setTimeout(function () {
            toastMagic.warning(notice);
        }, index * adjustmentNoticeDelay);
    });
}

function toastHoldNotices(data) {
    (data?.holdNotices ?? []).forEach((notice) => toastMagic.info(notice));
}

function updateHoldOrdersCounter(totalHoldOrders) {
    $(".total_hold_orders").text(totalHoldOrders)
        .toggleClass("d-none", (parseInt(totalHoldOrders) || 0) < 1);
}

function getCartQuantityMax(input) {
    const max = parseInt($(input).attr("max"));
    return Number.isNaN(max) ? cartQuantityMaxFallback : max;
}

document.addEventListener("keydown", function (event) {
    if (event.altKey && event.code === "KeyO") {
        $("#submit_order").click();
        event.preventDefault();
    }
    if (event.altKey && event.code === "KeyZ") {
        $("#payment_close").click();
        event.preventDefault();
    }
    if (event.altKey && event.code === "KeyS") {
        $("#order_complete").click();
        event.preventDefault();
    }
    if (event.altKey && event.code === "KeyC") {
        emptyCart();
        event.preventDefault();
    }
    if (event.altKey && event.code === "KeyA") {
        $("#add_new_customer").click();
        event.preventDefault();
    }
    if (event.altKey && event.code === "KeyN") {
        $("#submit_new_customer").click();
        event.preventDefault();
    }
    if (event.altKey && event.code === "KeyK") {
        $("#short-cut").click();
        event.preventDefault();
    }
    if (event.altKey && event.code === "KeyP") {
        $("#print_invoice").click();
        event.preventDefault();
    }
    if (event.altKey && event.code === "KeyQ") {
        $("#search").focus();
        $("#-pos-search-box").css("display", "none");
        event.preventDefault();
    }
    if (event.altKey && event.code === "KeyE") {
        $("#pos-search-box").css("display", "none");
        $("#extra_discount").click();
        event.preventDefault();
    }
    if (event.altKey && event.code === "KeyD") {
        $("#pos-search-box").css("display", "none");
        $("#coupon_discount").click();
        event.preventDefault();
    }
    if (event.altKey && event.code === "KeyB") {
        $("#invoice_close").click();
        event.preventDefault();
    }
    if (event.altKey && event.code === "KeyX") {
        $(".action-clear-cart").click();
        event.preventDefault();
    }
    if (event.altKey && event.code === "KeyR") {
        $(".action-new-order").click();
        event.preventDefault();
    }
});

function searchProducts(name) {
    productSearchRequest = $.get({
        url: $("#route-vendor-products-search-product").data("url"),
        dataType: "json",
        data: {
            name: name,
        },
        success: function (data) {
            $(".pos-search-card").removeClass("d-none").show();
            $("#pos-search-box").removeClass("d-none").show();
            $(".search-result-box").empty().html(data.result);
            renderSelectProduct();
            renderQuickViewSearchFunctionality();
        },
        complete: function (xhr) {
            if (productSearchRequest !== xhr) {
                return;
            }
            productSearchRequest = null;
            $(".pos-search").removeClass("is-searching");
        },
    });
}

function abortProductSearch() {
    clearTimeout(productSearchTimer);
    const pendingRequest = productSearchRequest;
    productSearchRequest = null;
    if (pendingRequest) {
        pendingRequest.abort();
    }
}

$(".search-bar-input").on("input", function () {
    abortProductSearch();
    let name = $(this).val();
    if (name.trim().length === 0) {
        $(".pos-search").removeClass("is-searching");
        $(".search-result-box").empty().hide();
        return;
    }
    $(".pos-search").addClass("is-searching");
    productSearchTimer = setTimeout(() => searchProducts(name), productSearchDelay);
});

$(".action-category-filter").on("change", (event) => {
    let getUrl = new URL(window.location.href);
    getUrl.searchParams.set("category_id", $(event.target).val());
    window.location.href = getUrl.toString();
});

function posCartHasLines() {
    return $("#cart-summary .pos-line").length > 0;
}

function renderCustomerAmountForPay() {
    if (!posCartHasLines()) {
        $(".action-form-submit").attr("disabled", true);
        return;
    }
    let walletBalance = parseFloat($(".customer-wallet-balance").val());
    let totalAmount = parseFloat($(".total-amount").val());
    let insufficient = walletBalance < totalAmount;
    let isWalletPayment = $('input[name="type"]:checked').val() === "wallet";
    let shouldDisable = insufficient && isWalletPayment;
    let button = $(".action-form-submit");
    let wrapper = $(".place-order-wrapper");
    button.attr("disabled", shouldDisable);
    if (shouldDisable) {
        button.removeAttr("data-toggle").removeAttr("data-target");
    } else {
        button.attr("data-toggle", "modal").attr("data-target", "#paymentModal");
    }
    if (shouldDisable) {
        wrapper.attr("title", "Insufficient wallet balance").attr("data-toggle", "tooltip");
        if (!wrapper.data('bs.tooltip')) {
            wrapper.tooltip();
        }
    } else {
        if (wrapper.data('bs.tooltip')) {
            wrapper.tooltip('dispose');
        }
        wrapper.removeAttr("title").removeAttr("data-toggle");
    }
}
function disableOrderPlaceButton() {
    var selectedPaymentType = $('input[name="type"]:checked').val();
    if (selectedPaymentType === 'wallet') {
        $('.action-form-submit').attr('disabled', true);
    } else {
        $('.action-form-submit').attr('disabled', false);
    }
}
const walkInCustomerItem = $(".custom_dropdown_list .action-customer-change[data-id='0']").first().clone();
let customerSearchRequest = null;

function renderCustomerOptions($list, customers) {
    $list.empty().append(walkInCustomerItem.clone());
    customers.forEach((customer) => {
        $list.append(
            $("<div>", {
                class: "custom_dropdown_item action-customer-change fs-12 fw-medium",
                "data-id": customer.id,
                text: customer.text,
            })
        );
    });
}

function searchCustomers($wrapper, searchValue) {
    if (customerSearchRequest) {
        customerSearchRequest.abort();
    }
    customerSearchRequest = $.get($("#route-vendor-pos-customer-search").data("url"), {searchValue: searchValue}, function (customers) {
        renderCustomerOptions($wrapper.find(".custom_dropdown_list"), customers);
        $wrapper.find(".custom_dropdown_list").show();
        $wrapper.find(".custom_dropdown_empty").hide();
    });
}

let customerSearchTimer = null;
const customerDropdownWrapper = document.querySelector(".custom_dropdown_wrapper");

if (customerDropdownWrapper) {
    customerDropdownWrapper.addEventListener("input", function (event) {
        if (!event.target.classList.contains("custom_dropdown_search")) {
            return;
        }
        event.stopPropagation();
        clearTimeout(customerSearchTimer);
        customerSearchTimer = setTimeout(function () {
            searchCustomers($(customerDropdownWrapper), event.target.value.trim());
        }, 300);
    }, true);

    customerDropdownWrapper.addEventListener("focusin", function (event) {
        if (event.target.classList.contains("custom_dropdown_search")) {
            searchCustomers($(customerDropdownWrapper), "");
        }
    });
}

$(document).on("click", ".custom_dropdown_list .action-customer-change", function () {
    const $wrapper = $(this).closest(".custom_dropdown_wrapper");
    $wrapper.find(".selected_text").text($(this).text().trim());
    $wrapper.find(".custom_dropdown_menu").hide();
    $.post({
        url: $("#route-vendor-pos-change-customer").data("url"),
        data: {
            _token: $('meta[name="_token"]').attr("content"),
            user_id: $(this).data('id'),
        },
        beforeSend: function () {
            $("#loading").fadeIn();
        },
        success: function (data) {
            $(".vendor-pos-customer-info").empty().html(data.view);
            $("#cart-summary").empty().html(data?.cart_view);
            updateHoldOrdersCounter(data.totalHoldOrders);
            posUpdateQuantityFunctionality();
            basicFunctionalityForCartSummary();
            renderCustomerAmountForPay();
            toastHoldNotices(data);
            toastAdjustmentNotices(data);
        },
        complete: function () {
            $("#loading").fadeOut();
        },
    });
});

$(".action-view-all-hold-orders").on("click", () => viewAllHoldOrders());
elementViewAllHoldOrdersSearch.on("input", () => viewAllHoldOrders("keyup"));

function viewAllHoldOrders(action = null) {
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
        },
    });
    $.post({
        url: $("#route-vendor-pos-view-hold-orders").data("url"),
        data: {
            customer: elementViewAllHoldOrdersSearch.val(),
        },
        beforeSend: function () {
            $("#loading").fadeIn();
        },
        success: function (data) {
            $("#hold-orders-modal-content").empty().html(data.view);
            if (action !== "keyup") {
                $("#hold-orders-modal-btn").click();
            }
            updateHoldOrdersCounter(data.totalHoldOrders);
        },
        complete: function () {
            $("#loading").fadeOut();
        },
    });
}

function renderSelectProduct() {
    $(".action-get-variant-for-already-in-cart").on("click", function () {
        getVariantForAlreadyInCart($(this).data("action"));
    });

    $(".action-add-to-cart").on("click", function () {
        addToCart();
    });

    $(".action-color-change").on("click", function () {
        let val = $(this).val();
        $(".color-border").removeClass("border-add");
        $("#label-" + val.id).addClass("border-add");
    });

    cartQuantityInitialize();
    getVariantPrice();
    $(".variant-change input").on("change", function () {
        $("#add-to-cart-form input[name=quantity]").val(1);
        $(".cart-qty-field").val(1);
        getVariantPrice();
    });
    $(".variant-change input , .cart-qty-field").on("change", function () {
        getVariantPrice();
    });
    $("#add-to-cart-form .in-cart-quantity-field").on("change", function () {
        getVariantPrice("already_in_cart");
    });
}

renderSelectProduct();
renderQuickViewFunctionality();

function renderQuickViewFunctionality() {
    $(".action-select-product").on("click", function () {
        quickView($(this).data("id"));
    });
}

function renderQuickViewSearchFunctionality() {
    $(".action-select-search-product").on("click", function () {
        quickView($(this).data("id"));
    });
}

function basicFunctionalityForCartSummary() {
    $(".option-buttons input:checked").trigger("change");
}

$(document).on("click", ".action-empty-alert-show", function () {
    toastMagic.warning($("#message-cart-is-empty").data("text"));
});

$(document).on("click", ".action-clear-cart", function () {
    document.location.href = $("#route-vendor-pos-clear-cart-ids").data("url");
});

$(document).on("click", ".action-new-order", function () {
    Swal.fire({
        title: messageAreYouSure,
        text: $("#message-you-want-to-create-new-order").data("text"),
        icon: "warning",
        showCancelButton: true,
        cancelButtonColor: "#dd3333",
        confirmButtonColor: "#161853",
        cancelButtonText: getNoWord,
        confirmButtonText: getYesWord,
        reverseButtons: true,
    }).then((result) => {
        if (result.value) {
            document.location.href = $("#route-vendor-pos-new-cart-id").data("url");
        }
    });
});

$(document).on("click", ".action-empty-cart", emptyCart);

function emptyCart() {
    Swal.fire({
        title: messageAreYouSure,
        text: $("#message-you-want-to-remove-all-items-from-cart").data("text"),
        icon: "warning",
        showCancelButton: true,
        cancelButtonColor: "#dd3333",
        confirmButtonColor: "#161853",
        cancelButtonText: getNoWord,
        confirmButtonText: getYesWord,
        reverseButtons: true,
    }).then((result) => {
        if (result.value) {
            $.post(
                $("#route-vendor-pos-empty-cart").data("url"),
                {
                    _token: $('meta[name="_token"]').attr("content"),
                },
                function (data) {
                    renderCartSummary(data.view);
                    basicFunctionalityForCartSummary();
                    posUpdateQuantityFunctionality();
                    updateProductCounts(data);
                    toastMagic.info($("#message-item-has-been-removed-from-cart").data("text"));
                }
            );
        }
    });
}

let isPlacingOrder = false;

$(document).on("click", ".action-form-submit", function () {
    if (isPlacingOrder || $(this).prop("disabled") || !checkedPaidAmount()) {
        return;
    }
    Swal.fire({
        title: messageAreYouSure,
        icon: "warning",
        text: $(this).data("message"),
        showCancelButton: true,
        showConfirmButton: true,
        confirmButtonColor: "#1455AC",
        cancelButtonColor: "#d33",
        cancelButtonText: getNoWord,
        confirmButtonText: getYesWord,
        reverseButtons: true,
    }).then(function (result) {
        if (result.value) {
            placeOrder();
        }
    });
});

function placeOrder() {
    if (isPlacingOrder) {
        return;
    }
    isPlacingOrder = true;
    $.ajaxSetup({
        headers: {
            "X-XSRF-TOKEN": $('meta[name="csrf-token"]').attr("content"),
        },
    });
    $.post({
        url: $("#order-place").attr("action"),
        data: new FormData(document.getElementById("order-place")),
        contentType: false,
        processData: false,
        beforeSend: function () {
            $("#loading").fadeIn();
        },
        success: function (response) {
            if (response?.status === "error") {
                isPlacingOrder = false;
                toastMagic.error(response.message);
                if (response.view) {
                    renderCartSummary(response.view);
                    basicFunctionalityForCartSummary();
                    posUpdateQuantityFunctionality();
                }
            } else if (Boolean(response.checkProductTypeForWalkingCustomer) === true) {
                isPlacingOrder = false;
                $(".alert--message-for-pos").addClass("show").addClass("active");
                $(".alert--message-for-pos .warning-message").empty().html(response.message);
                $(".offcanvasAddNewCustomer").addClass("active");
                setTimeout(() => {
                    $(".alert--message-for-pos").removeClass("active");
                }, 5000);
            } else {
                location.reload();
            }
        },
        error: function () {
            isPlacingOrder = false;
        },
        complete: function () {
            $("#loading").fadeOut();
        },
    });
}

function checkedPaidAmount() {
    let paidAmount = $(".pos-paid-amount-element");
    if ($(".paid-by-cash").prop("checked") && paidAmount.val() === "") {
        toastMagic.error($("#message-enter-valid-amount").data("text"));
        return false;
    }
    if ($(".paid-by-cash").prop("checked") && parseFloat(paidAmount.val()) < parseFloat(paidAmount.attr("min"))) {
        toastMagic.error($("#message-less-than-total-amount").data("text"));
        return false;
    }
    return true;
}

$(document).on("change", ".option-buttons input", function () {
    renderCustomerAmountForPay();
    let type = $(this).val();
    if ($(this).is(":checked")) {
        $(".cash-change-section").hide();
        if (type === "cash") {
            $(".cash-change-amount").show();
        } else if (type === "card") {
            $(".cash-change-card").removeClass("d-none").show();
        } else if (type === "wallet") {
            let insufficientBalanceMessage = $("#message-insufficient-balance");
            let cashChangeWallet = $(".cash-change-wallet");
            if (parseFloat($(".customer-wallet-balance").val()) < parseFloat($(".total-amount").val())) {
                insufficientBalanceMessage.text(insufficientBalanceMessage.data("text"));
            }
            cashChangeWallet.show();
            cashChangeWallet.removeClass("d-none").show();
        }
    }
});

$(document).on("keypress", ".pos-paid-amount-element", function (event) {
    let charCode = event.which || event.keyCode;
    let inputValue = $(this).val();

    if ((charCode < 48 || charCode > 57) && charCode !== 46) {
        event.preventDefault();
    }

    if (charCode === 46 && inputValue.includes(".")) {
        event.preventDefault();
    }
});

function roundMoneyAmount(value, decimals) {
    const factor = Math.pow(10, Math.max(0, decimals));
    const scaled = Number((value * factor).toFixed(6));
    const rounded = Math.round(Math.abs(scaled));
    if (rounded === 0) {
        return 0;
    }
    return (scaled < 0 ? -rounded : rounded) / factor;
}

function formatMoneyDigits(value, decimals) {
    const parts = Math.abs(value).toFixed(Math.max(0, decimals)).split(".");
    const whole = parts[0].replace(/\B(?=(\d{3})+$)/g, ",");
    return parts.length > 1 ? whole + "." + parts[1] : whole;
}

function getMoneyDecimalPoint() {
    const decimalPoint = parseInt($("#get-decimal-point").data("decimal-point"), 10);
    return Number.isNaN(decimalPoint) ? 2 : Math.max(0, decimalPoint);
}

$(document).on("input", ".pos-paid-amount-element", function () {
    let minimumAmount = parseFloat($(this).attr("min")) || 0;
    let GivenAmount = parseFloat($(this).val()) || 0;
    let currencyPosition = $(this).data("currency-position");
    let currencySymbol = $(this).data("currency-symbol");
    let decimalPoint = getMoneyDecimalPoint();
    $("#submit_order").attr("disabled", isPlacingOrder || GivenAmount < minimumAmount);
    let change = roundMoneyAmount(GivenAmount - minimumAmount, decimalPoint);
    let sign = change < 0 ? "-" : "";
    let amount = formatMoneyDigits(change, decimalPoint);
    let result = "";

    if (currencyPosition?.toString() === "left") {
        result = sign + currencySymbol + amount;
    } else {
        result = sign + amount + currencySymbol;
    }
    $(".pos-change-amount-element").text(result);
});

$(document).on("click", "#pos-extra-discount-remove-vendor", function (event) {
    event.preventDefault();
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
        },
    });
    $.post({
        url: $("#route-vendor-pos-remove-discount").data("url"),
        beforeSend: function () {
            $("#loading").fadeIn();
        },
        success: function (data) {
            $("#add-discount").modal("hide");
            $(".modal-backdrop").addClass("d-none");
            renderCartSummary(data.view);
            if (data.extraDiscountAmount && parseFloat(data.extraDiscountAmount) > 0) {
                $("#pos-extra-discount-remove-vendor").removeClass("d-none");
            } else {
                $("#dis_amount").val(0);
                $("#type_ext_dis").prop("selectedIndex", 0);
                $("#pos-extra-discount-remove-vendor").addClass("d-none");
            }
            basicFunctionalityForCartSummary();
            posUpdateQuantityFunctionality();
            viewAllHoldOrders("keyup");
        },
        complete: function () {
            $("#loading").fadeOut();
            $(".modal-backdrop").addClass("d-none");
            $(".footer-offset").removeClass("modal-open");
        }
    });
});


$(".action-extra-discount").on("click", function (event) {
    let discount = $("#dis_amount").val();
    let type = $("#type_ext_dis").val();
    if (discount.length === 0) {
        toastMagic.error($(this).data('error-message'));
        event.preventDefault();
    } else if (discount > 0) {
        $.ajaxSetup({
            headers: {
                "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
            },
        });
        $.post({
            url: $("#route-vendor-pos-update-discount").data("url"),
            data: {
                discount: discount,
                type: type,
            },
            beforeSend: function () {
                $("#loading").fadeIn();
            },
            success: function (data) {
                if (data.extraDiscount === "success") {
                    toastMagic.success($("#message-extra-discount-added-successfully").data("text"));
                } else if (data.extraDiscount === "empty") {
                    toastMagic.warning($("#message-cart-is-empty").data("text"));
                } else {
                    toastMagic.warning($("#message-this-discount-is-not-applied-for-this-amount").data("text"));
                }
                $('#add-discount').modal('hide');
                $(".modal-backdrop").addClass("d-none");
                renderCartSummary(data.view);
                if (data.extraDiscountAmount && parseFloat(data.extraDiscountAmount) > 0) {
                    $("#pos-extra-discount-remove-vendor").removeClass("d-none");
                } else {
                    $("#pos-extra-discount-remove-vendor").addClass("d-none");
                }
                basicFunctionalityForCartSummary();
                posUpdateQuantityFunctionality();
                viewAllHoldOrders("keyup");
                $("#search").focus();
            },
            complete: function () {
                $(".modal-backdrop").addClass("d-none");
                $(".footer-offset").removeClass("modal-open");
                $("#loading").fadeOut();
            },
        });
    } else {
        toastMagic.warning($("#message-amount-can-not-be-negative-or-zero").data("text"));
    }
});

$(".action-coupon-discount").on("click", function (event) {
    let couponCode = $("#coupon_code").val();
    if (couponCode.length === 0) {
        toastMagic.error($(this).data('error-message'));
        event.preventDefault();
    } else {
        $.ajaxSetup({
            headers: {
                "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
            },
        });
        $.post({
            url: $("#route-vendor-pos-coupon-discount").data("url"),
            data: {
                coupon_code: couponCode,
            },
            beforeSend: function () {
                $("#loading").fadeIn();
            },
            success: function (data) {
                if (data.coupon === "success") {
                    toastMagic.success($("#message-coupon-added-successfully").data("text"));
                } else if (data.coupon === "amount_low") {
                    toastMagic.warning($("#message-this-discount-is-not-applied-for-this-amount").data("text"));
                } else if (data.coupon === "cart_empty") {
                    toastMagic.warning($("#message-cart-is-empty").data("text"));
                } else {
                    toastMagic.warning($("#message-coupon-is-invalid").data("text"));
                }
                $('#add-coupon-discount').modal('hide');
                renderCartSummary(data.view);
                $("#search").focus();
                basicFunctionalityForCartSummary();
                posUpdateQuantityFunctionality();
                viewAllHoldOrders("keyup");
            },
            complete: function () {
                $(".modal-backdrop").addClass("d-none");
                $(".footer-offset").removeClass("modal-open");
                $("#loading").fadeOut();
            },
        });
    }
});

basicFunctionalityForCartSummary();
posUpdateQuantityFunctionality();

$(document).on("change", ".action-pos-update-quantity", function (event) {
    if (!event.originalEvent) return;
    sanitizeAndValidateQuantityInput(this);
    let getKey = $(this).data("product-key");
    let quantity = $(this).val();
    let variant = $(this).data("product-variant");
    getPOSUpdateQuantity(getKey, quantity, event, variant);
});

function posUpdateQuantityFunctionality() {
    $(document).off("click", ".qty-count").on("click", ".qty-count", function () {
        let $btn = $(this);
        let $group = $btn.closest(".qty-input-group");
        let $input = $group.find(".product-qty");
        let oldValue = parseInt($input.val()) || 1;
        let action = $btn.data("action");
        let min = parseInt($input.attr("min")) || 1;
        let max = getCartQuantityMax($input);
        let newValue = oldValue;

        if (action === "minus") {
            if (oldValue <= min) {
                toastMagic.warning(($('#message-product-quantity-cannot-be-less-then-one').data('text')))
                return;
            } else {
                newValue = oldValue - 1;
            }
        } else if (action === "plus" && oldValue < max) {
            newValue = oldValue + 1;
        }
        $input.val(newValue).trigger({type: "change", originalEvent: true});
        toggleQuantityStepperButtons($group);
    });

    $(".qty-input-group").each(function () {
        toggleQuantityStepperButtons($(this));
    });
}

function toggleQuantityStepperButtons($group) {
    let $input = $group.find(".product-qty");
    let value = parseInt($input.val()) || 1;
    let min = parseInt($input.attr("min")) || 1;
    let max = getCartQuantityMax($input);
    $group.find('[data-action="minus"]').prop("disabled", value <= min);
    $group.find('[data-action="plus"]').prop("disabled", value >= max);
}

$(document).on("focus", ".action-pos-update-quantity", function () {
    $(this).select();
});

function renderCartSummary(view) {
    const cartScrollTop = $("#cart-summary .pos-cart-scroll").scrollTop() || 0;
    $("#cart-summary").empty().html(view);
    $("#cart-summary .pos-cart-scroll").scrollTop(cartScrollTop);
    $('#cart-summary [data-toggle="tooltip"]').tooltip({trigger: "hover"});
}

document.addEventListener('input', function(event) {
    if (event.target.classList.contains('action-pos-update-quantity')) {
        sanitizeAndValidateQuantityInput(event.target);
    }
});


function sanitizeAndValidateQuantityInput(inputElement) {
    inputElement.value = inputElement.value.replace(/[^0-9]/g, '').replace(/^0+/, '');
    const minAttr = inputElement.getAttribute("min");
    const maxAttr = inputElement.getAttribute("max");
    const min = minAttr ? parseInt(minAttr) : 1;
    const max = maxAttr ? parseInt(maxAttr) : Infinity;
    const val = parseInt(inputElement.value);
    if (inputElement.value !== '' && (val < min || val > max)) {
        inputElement.value = val < min ? min : max;
    }
}


function getPOSUpdateQuantity(key, qty, e, variant = null) {
    if (qty !== "") {
        $.post(
            $("#route-vendor-pos-update-quantity").data("url"),
            {
                _token: $('meta[name="_token"]').attr("content"),
                key: key,
                quantity: qty,
                variant: variant,
            },
            function (data) {
                updateQuantityResponseProcess(data);
            }
        );
    } else {
        let element = $(e.target);
        let minValue = parseInt(element.attr("min"));
        $.post(
            $("#route-vendor-pos-update-quantity").data("url"),
            {
                _token: $('meta[name="_token"]').attr("content"),
                key: key,
                quantity: minValue,
                variant: variant,
            },
            function (data) {
                updateQuantityResponseProcess(data);
            }
        );
    }

    if (e.type == "keydown") {
        if (
            $.inArray(e.keyCode, [46, 8, 9, 27, 13, 190]) !== -1 ||
            (e.keyCode == 65 && e.ctrlKey === true) ||
            (e.keyCode >= 35 && e.keyCode <= 39)
        ) {
            return;
        }
        if (
            (e.shiftKey || e.keyCode < 48 || e.keyCode > 57) &&
            (e.keyCode < 96 || e.keyCode > 105)
        ) {
            e.preventDefault();
        }
    }
}

function updateQuantityResponseProcess(data) {
    if (data.productType === "physical" && data.qty < 0) {
        toastMagic.warning($("#message-product-quantity-is-not-enough").data("text"));
    }
    if (data.quantityUpdate == 1) {
        toastMagic.success($("#message-product-quantity-updated").data("text"));
    }
    renderCartSummary(data.view);
    updateProductCounts(data);
    basicFunctionalityForCartSummary();
    posUpdateQuantityFunctionality();
    viewAllHoldOrders("keyup");
    toastAdjustmentNotices(data);
}

let dropdownSelect = $("#dropdown-order-select");
dropdownSelect.on(
    "click",
    ".dropdown-menu .dropdown-item:not(:last-child)",
    function () {
        let selectedText = $(this).text();
        dropdownSelect.find(".dropdown-toggle").text(selectedText);
    }
);

$("#order-place").submit(function (eventObj) {
    eventObj.preventDefault();
    let customerValue = $("#customer").val();
    if (customerValue) {
        $(this).append(
            '<input type="hidden" name="user_id" value="' +
            customerValue +
            '" /> '
        );
    }
    return true;
});

$(function () {
    $(document).on("click", "input[type=number]", function () {
        this.select();
    });
});

window.addEventListener("click", function (event) {
    let searchResultBoxes =
        document.getElementsByClassName("search-result-box");
    for (let i = 0; i < searchResultBoxes.length; i++) {
        let searchResultBox = searchResultBoxes[i];
        if (
            event.target !== searchResultBox &&
            !searchResultBox.contains(event.target)
        ) {
            searchResultBox.style.display = "none";
        }
    }
});

$(document).on("click", ".action-cart-change", function () {
    let dynamicUrl = $("#route-vendor-pos-change-cart-editable").data("url");
    window.location.href = dynamicUrl.replace(":value", encodeURIComponent($(this).data("cart")));
});

$(document).on("click", ".action-cancel-customer-order", function () {
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
        },
    });
    $.post({
        url: $("#route-vendor-pos-cancel-order").data("url"),
        data: {
            cart_id: $(this).data("cart-id"),
        },
        beforeSend: function () {
            $("#loading").fadeIn();
        },
        success: function (data) {
            $("#hold-orders-modal-content").empty().html(data.view);
            updateHoldOrdersCounter(data.totalHoldOrders);
            if (elementViewAllHoldOrdersSearch.val()) {
                viewAllHoldOrders("keyup");
            }
            toastMagic.success(data.message);
        },
        complete: function () {
            $("#loading").fadeOut();
        },
    });
});

$(".action-print-invoice").on("click", function () {
    printDiv($(this).data("value"));
});

function printDiv(divName) {
    let printContents = document.getElementById(divName).innerHTML;
    let originalContents = document.body.innerHTML;
    document.body.innerHTML = printContents;
    window.print();
    document.body.innerHTML = originalContents;
}

$(".action-print-pos-invoice").on("click", function () {
    const divName = $(this).data("print");
    printSpecificSectionWithPrintArea(divName)
});

function printSpecificSectionWithPrintArea(selector) {
    try {
        $(selector).printThis();
    } catch (e) {
        console.error("Printing failed:", e);
    }
}

const renderRippleEffect = () => {
    function createRipple(event) {
        const button = event.currentTarget;
        const circle = document.createElement("span");
        const diameter = Math.max(button.clientWidth, button.clientHeight);
        const radius = diameter / 2;
        circle.style.width = circle.style.height = `${diameter}px`;
        circle.classList.add("ripple");
        const ripple = button.getElementsByClassName("ripple")[0];
        if (ripple) {
            ripple.remove();
        }
        button.appendChild(circle);
    }
    const buttons = document.getElementsByClassName("btn-number");
    for (const button of buttons) {
        button.addEventListener("click", createRipple);
    }
};

function quickView(product_id) {
    $.ajax({
        url: $("#route-vendor-pos-quick-view").data("url"),
        type: "GET",
        data: {
            product_id: product_id,
        },
        dataType: "json",
        beforeSend: function () {
            $("#loading").fadeIn();
        },
        success: function (data) {
            $("#quick-view-modal").empty().html(data.view);
            $('#quick-view-modal [data-toggle="tooltip"]').tooltip({
                container: 'body'
            });
            initSliderWithZoom();
            renderSelectProduct();
            renderRippleEffect();
            closeAlertMessage();
            $("#quick-view").modal("show");
            toggleQuickViewDescriptionControl();
        },
        complete: function () {
            $("#loading").fadeOut();
        },
    });
}

function toggleQuickViewDescriptionControl() {
    const $body = $("#quick-view .pos-qv__description-body");
    if ($body.length) {
        $("#quick-view .pos-qv__description-toggle").toggleClass("d-none", $body[0].scrollHeight <= $body[0].clientHeight);
    }
}

$(document).on("shown.bs.modal", "#quick-view", toggleQuickViewDescriptionControl);

$(document).on("click", "#quick-view .pos-qv__description-toggle", function () {
    const $body = $(this).siblings(".pos-qv__description-body");
    const isExpanded = $body.toggleClass("is-expanded").hasClass("is-expanded");
    $(this).text($(this).data(isExpanded ? "less-label" : "more-label"));
});

function getVariantForAlreadyInCart(event = null) {
    let current_val = parseFloat($(".in-cart-quantity-field").val());

    if (current_val > 0) {
        $(".in-cart-quantity-minus").removeAttr("disabled");
        if (event == "plus") {
            $(".in-cart-quantity-field").val(current_val + 1);
        } else {
            $(".in-cart-quantity-field").val(current_val - 1);
            if (current_val <= 2) {
                $(".in-cart-quantity-minus").attr("disabled", true);
            }
        }
    } else {
        $(".in-cart-quantity-minus").attr("disabled", true);
    }
    getVariantPrice("already_in_cart");
}

function checkAddToCartValidity() {
    var names = {};
    $("#add-to-cart-form input:radio").each(function () {
        names[$(this).attr("name")] = true;
    });
    var count = Object.keys(names).length;
    if (count === 0) {
        return true;
    }
    var checkedCount = 0;
    $.each(names, function (name) {
        if ($("input:radio[name='" + name + "']:checked").length > 0) {
            checkedCount++;
        }
    });
    return checkedCount === count;
}

function cartQuantityInitialize() {
    $(".btn-number").click(function (e) {
        e.preventDefault();

        let fieldName = $(this).attr("data-field");
        let type = $(this).attr("data-type");
        let input = $("input[name='" + fieldName + "']");
        let currentVal = parseInt(input.val());

        if (!isNaN(currentVal)) {
            if (type == "minus") {
                if (currentVal > input.attr("min")) {
                    input.val(currentVal - 1).change();
                }
                if (parseInt(input.val()) == input.attr("min")) {
                    $(this).attr("disabled", true);
                }
            } else if (type == "plus") {
                if (currentVal < input.attr("max")) {
                    input.val(currentVal + 1).change();
                }
                if (parseInt(input.val()) == input.attr("max")) {
                    $(this).attr("disabled", true);
                }
            }
        } else {
            input.val(0);
        }
    });

    $(".input-number").focusin(function () {
        $(this).data("oldValue", $(this).val());
    });

    $(".input-number").change(function () {
        sanitizeAndValidateQuantityInput(this);
        let minValue = parseInt($(this).attr("min"));
        let maxValue = parseInt($(this).attr("max"));
        let valueCurrent = parseInt($(this).val());
        let name = $(this).attr("name");
        if (valueCurrent >= minValue) {
            $(".btn-number[data-type='minus'][data-field='" + name + "']").removeAttr("disabled");
        } else {
            sanitizeAndValidateQuantityInput(this);
            $(this).val($(this).data("oldValue"));
        }
        if (valueCurrent <= maxValue) {
            $(".btn-number[data-type='plus'][data-field='" + name + "']").removeAttr("disabled");
        }
    });
    $(".in-cart-quantity-field").keydown(function(){
        sanitizeAndValidateQuantityInput(this);
    });
    $(".in-cart-quantity-field").on('change',function(){
        sanitizeAndValidateQuantityInput(this);
    });
    $(".input-number").keydown(function (e) {
        if (
            $.inArray(e.keyCode, [46, 8, 9, 27, 13, 190]) !== -1 ||
            (e.keyCode == 65 && e.ctrlKey === true) ||
            (e.keyCode >= 35 && e.keyCode <= 39)
        ) {
            return;
        }
        if (
            (e.shiftKey || e.keyCode < 48 || e.keyCode > 57) &&
            (e.keyCode < 96 || e.keyCode > 105)
        ) {
            e.preventDefault();
        }
       sanitizeAndValidateQuantityInput(this);
    });
}

function updateProductDetailsTopSection(response) {
    let formSelector = ".add-to-cart-details-form";
    $(formSelector).find(".discounted-unit-price").html(response?.discounted_unit_price);
    $(formSelector).find(".product-details-chosen-price-amount").html(response?.price);
    $(formSelector).find(".product-total-unit-price").html(response?.discount_amount > 0 ? response?.total_unit_price : "");

    if (response?.discount_amount > 0) {
        if (response?.discount_type === 'flat') {
            $(formSelector).find(".discounted_badge").html(`${response?.discount}`);
        } else {
            $(formSelector).find(".discounted_badge").html(`- ${response?.discount}`);
        }
        $(formSelector).find(".discounted-badge-element").removeClass('d-none');
    } else {
        $(formSelector).find(".discounted-badge-element").addClass('d-none');
    }
}

function getVariantPrice(type = null) {
    if (
        $("#add-to-cart-form input[name=quantity]").val() > 0 &&
        checkAddToCartValidity()
    ) {
        $.ajaxSetup({
            headers: {
                "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
            },
        });
        $.ajax({
            type: "POST",
            url:
                $("#route-vendor-pos-get-variant-price").data("url") +
                (type ? "?type=" + type : ""),
            data: $("#add-to-cart-form").serializeArray(),
            success: function (response) {
                if (response.quantity !== undefined) {
                    $('input[name="quantity"]').attr('max', response.quantity);
                    $(".current-stock-qty").text(response.quantity);
                }
                updateProductDetailsTopSection(response);

                let price;
                let discount;
                if (response.allVariationsOutOfStock) {
                    setStockStatusChip(0);
                    setAddToCartLabel($("#message-stock-out").data("text"));
                    $(".quick-view-modal-add-cart-button").prop("disabled", true);
                    $(".default-quantity-system").addClass("d-none");
                    $(".in-cart-quantity-system").addClass("d-none");
                    return;
                } else {
                    $(".quick-view-modal-add-cart-button").prop("disabled", false);
                }
                if (response.inCartStatus == 0) {
                    $(".default-quantity-system").removeClass("d-none");
                    setAddToCartLabel($("#message-add-to-cart").data("text"));
                    $(".in-cart-quantity-system")
                        .addClass("d--none");
                    $(".default-quantity-system")
                        .removeClass("d--none");
                    price = response.price;
                    stockStatus(response.quantity, 'cart-qty-field-plus', 'cart-qty-field')
                } else {
                    $(".default-quantity-system")
                        .addClass("d--none");
                    $(".in-cart-quantity-system")
                        .removeClass("d--none");
                    setAddToCartLabel($("#message-update-to-cart").data("text"));

                    if (type == null) {
                        $(".in-cart-quantity-field").val(response.inCartData.quantity);
                        response.inCartData.quantity == 1
                            ? buttonDisableOrEnableFunction('in-cart-quantity-minus', true)
                            : "";
                        price = response.inCartData.price;
                    } else {
                        price = response.price;
                    }

                    stockStatus(response.quantity, 'in-cart-quantity-plus', 'in-cart-quantity-field')
                }
                setProductData('add-to-cart-details-form', price, response?.discount_text);
            },
        });
    }
}
function updateProductCounts(data) {
    $(".product-add-count").addClass("d-none").text("");
    if (data.productCounts) {
        $.each(data.productCounts, function(productId, count) {
            const countElement = $("#product-added-to-cart-" + productId);
            if (countElement.length) {
                countElement.text(count).removeClass("d-none");
            }
        });
    }
}
function addToCart(form_id = "add-to-cart-form") {
    if (checkAddToCartValidity()) {
        $.ajaxSetup({
            headers: {
                "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
            },
        });
        $.post({
            url: $("#route-vendor-pos-add-to-cart").data("url"),
            data: $("#" + form_id).serializeArray(),
            beforeSend: function () {
                $("#loading").fadeIn();
            },
            success: function (data) {
                if (data.data == 1) {
                    renderCartSummary(data.view);
                    toastMagic.success($("#message-cart-updated").data("text"));
                    data.inCartData && data.inCartData == 1
                        ? $(".in-cart-quantity-field").val(data.requestQuantity)
                        : "";
                    updateProductCounts(data);
                    basicFunctionalityForCartSummary();
                    toastAdjustmentNotices(data);
                    return false;
                } else if (data.data == 0) {
                    Swal.fire({
                        icon: "warning",
                        title: $("#message-cart-word").data("text"),
                        text: $("#message-sorry-product-is-out-of-stock").data(
                            "text"
                        ),
                    });
                    updateProductCounts(data);
                    return false;
                } else if (data.data == 'custom-error') {
                    Swal.fire({
                        icon: "warning",
                        title: data?.title ?? $("#message-cart-word").data("text"),
                        text: data?.text ?? $("#message-sorry-product-is-out-of-stock").data(
                            "text"
                        ),
                    });
                    updateProductCounts(data);
                    return false;
                } else {
                    $(".in-cart-quantity-field").val(data.requestQuantity);
                    getVariantPrice();
                    setTimeout(function () {
                        $(".cart-qty-field").val(1);
                    }, 500);
                }
                $(".close-quick-view-modal").click();

                toastMagic.success($("#message-item-has-been-added-in-your-cart").data("text"));
                renderCartSummary(data.view);
                updateProductCounts(data);
                viewAllHoldOrders("keyup");
                abortProductSearch();
                $(".pos-search").removeClass("is-searching");
                $(".search-result-box").empty().hide();
                $("#search").val("");
                basicFunctionalityForCartSummary();
                posUpdateQuantityFunctionality();
                toastAdjustmentNotices(data);
            },
            complete: function () {
                $("#loading").fadeOut();
            },
        });
    } else {
        Swal.fire({
            icon: "warning",
            title: $("#message-cart-word").data("text"),
            text: $("#message-please-choose-all-the-options").data("text"),
        });
    }
}
$(document).on("click", ".remove-from-cart", function () {
    let id = $(this).data("id");
    let variant = $(this).data("variant");
    $.post(
        $("#route-vendor-pos-remove-cart").data("url"),
        {
            _token: $('meta[name="_token"]').attr("content"),
            id: id,
            variant: variant,
        },
        function (data) {
            renderCartSummary(data.view);
            if (data.errors) {
                for (let index = 0; index < data.errors.length; index++) {
                    setTimeout(() => {
                        toastMagic.error(data.errors[index].message);
                    }, index * 500);
                }
            } else {
                toastMagic.info($("#message-item-has-been-removed-from-cart").data("text"));
                viewAllHoldOrders("keyup");
                toastAdjustmentNotices(data);
            }
            updateProductCounts(data);
            basicFunctionalityForCartSummary();
            posUpdateQuantityFunctionality();
        }
    );
});

$(".js-example-matcher").select2({
    matcher: matchCustom,
});

function matchCustom(params, data) {
    if ($.trim(params.term) === "") {
        return data;
    }
    if (typeof data.text === "undefined") {
        return null;
    }

    if (data.text.toLowerCase().indexOf(params.term.toLowerCase()) > -1) {
        let modifiedData = $.extend({}, data, true);
        return modifiedData;
    }
    return null;
}

function closeAlertMessage() {
    $('.close-alert-message').on('click', function () {
        $('.pos-alert-message').addClass('d-none');
    })
}

function productStockMessage(type,) {
    $('.product-stock-message').empty().html($('#get-product-stock-message').data(type))
    $('.pos-alert-message').removeClass('d-none');
}
function setStockStatusChip(quantity) {
    let isInStock = quantity > 0;

    $(".stock-status-in-quick-view")
        .toggleClass("text-success", isInStock)
        .toggleClass("text-danger", !isInStock)
        .text(
            isInStock
                ? $("#message-stock-id").data("text")
                : $("#message-stock-out").data("text")
        );
}

function stockStatus(quantity, buttonDisableOrEnableClassName, inputQuantityClassName) {
    let inputQuantity = $('.' + inputQuantityClassName);

    setStockStatusChip(quantity);

    if (quantity <= 0) {
        productStockMessage('out-of-stock')
        buttonDisableOrEnableFunction(buttonDisableOrEnableClassName, true);
        inputQuantity.val(1);
        $(".btn-number[data-type='minus']").attr('disabled', true);
    } else if (Number(inputQuantity.val()) > quantity) {
        productStockMessage('limited-stock');
        buttonDisableOrEnableFunction(buttonDisableOrEnableClassName, true);
        inputQuantity.val(quantity);
    } else if (Number(inputQuantity.val()) === Number(quantity)) {
        $('.pos-alert-message').addClass('d-none');
        buttonDisableOrEnableFunction(buttonDisableOrEnableClassName, true);
    }
    else {
        $('.pos-alert-message').addClass('d-none');
        buttonDisableOrEnableFunction(buttonDisableOrEnableClassName, false);
    }
}

function toggleDiscountChip() {
    const hasDiscount = $(".set-discount-amount").text().trim().length > 0;
    $(".set-discount-wrapper").toggleClass("d-flex", hasDiscount).toggleClass("d-none", !hasDiscount).toggle(hasDiscount);
}

function setProductData(parentClass, price, discount) {
    $('.' + parentClass + ' ' + '.set-discount-amount').html(discount);
    toggleDiscountChip();
}

function setAddToCartLabel(text) {
    $(".quick-view-modal-add-cart-button").find(".quick-view-add-cart-label").text(text);
}
$('.close-alert--message-for-pos').on('click', function () {
    $('.alert--message-for-pos').removeClass('active');
})

function initSliderWithZoom() {
    $(".easyzoom").each(function () {
        $(this).easyZoom();
    });

    new Swiper(".quickviewSlider2", {
        slidesPerView: 1,
        spaceBetween: 10,
        loop: false,
        thumbs: {
            swiper: new Swiper(".quickviewSliderThumb2", {
                spaceBetween: 10,
                slidesPerView: 'auto',
                watchSlidesProgress: true,
                navigation: {
                    nextEl: ".swiper-quickview-button-next",
                    prevEl: ".swiper-quickview-button-prev",
                },
            }),
        },
    });
}


function initPosInfiniteScroll() {
    const grid = document.getElementById("pos-product-scroll");
    const sentinel = grid?.querySelector(".pos-scroll-sentinel");
    if (!grid || !sentinel) {
        return;
    }

    let isLoading = false;

    const stopObserving = () => {
        observer.disconnect();
        sentinel.remove();
    };

    const loadNextPage = () => {
        if (isLoading || grid.dataset.hasMore !== "1") {
            return;
        }
        isLoading = true;
        grid.classList.add("is-loading");

        const params = new URLSearchParams(window.location.search);
        params.set("page", grid.dataset.nextPage);

        $.get({
            url: grid.dataset.url + "?" + params.toString(),
            dataType: "json",
            success: function (data) {
                const $items = $($.parseHTML(data.view));
                $(sentinel).before($items);
                $items.filter(".action-select-product").on("click", function () {
                    quickView($(this).data("id"));
                });

                grid.dataset.nextPage = String(parseInt(grid.dataset.nextPage) + 1);
                grid.dataset.hasMore = data.hasMorePages ? "1" : "0";
                updateProductCounts(data);
            },
            complete: function () {
                isLoading = false;
                grid.classList.remove("is-loading");
                if (grid.dataset.hasMore !== "1") {
                    stopObserving();
                }
            },
        });
    };

    const observer = new IntersectionObserver(
        (entries) => {
            if (entries.some((entry) => entry.isIntersecting)) {
                loadNextPage();
            }
        },
        { root: grid, rootMargin: "400px" }
    );

    if (grid.dataset.hasMore === "1") {
        observer.observe(sentinel);
    } else {
        sentinel.remove();
    }
}

initPosInfiniteScroll();

let holdOrderItemsPopupHideTimeout;
let holdOrderItemsPopupTrackingInterval;

function hideHoldOrderItemsPopup($popup) {
    holdOrderItemsPopupHideTimeout = setTimeout(() => {
        $popup.removeClass("show");
        clearInterval(holdOrderItemsPopupTrackingInterval);
    }, 100);
}

$(document).on("mouseenter", ".table-items", function () {
    const $popup = $(this).find(".table-items-popup");
    const trigger = this;

    $(".table-items-popup").not($popup).removeClass("show");
    clearTimeout(holdOrderItemsPopupHideTimeout);
    $popup.addClass("show");

    const updatePopupPosition = () => {
        const rect = trigger.getBoundingClientRect();
        $popup.css({
            top: rect.top + rect.height + 5 + "px",
            left: rect.left + rect.width / 2 - $popup.outerWidth() / 2 + "px",
        });
    };

    updatePopupPosition();
    clearInterval(holdOrderItemsPopupTrackingInterval);
    holdOrderItemsPopupTrackingInterval = setInterval(updatePopupPosition, 30);
});

$(document).on("mouseleave", ".table-items", function () {
    hideHoldOrderItemsPopup($(this).find(".table-items-popup"));
});

$(document).on("mouseenter", ".table-items-popup", function () {
    clearTimeout(holdOrderItemsPopupHideTimeout);
});

$(document).on("mouseleave", ".table-items-popup", function () {
    hideHoldOrderItemsPopup($(this));
});

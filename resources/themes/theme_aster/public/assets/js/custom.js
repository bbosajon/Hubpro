"use strict";

if (typeof window.queueLocaleSwitchToast !== "function") {
    window.queueLocaleSwitchToast = function (message) {
        try {
            sessionStorage.setItem("locale-switch-toast", message);
        } catch (error) {
            toastMagic.success(message);
        }
    };

    $(function () {
        let queuedMessage = null;

        try {
            queuedMessage = sessionStorage.getItem("locale-switch-toast");
            sessionStorage.removeItem("locale-switch-toast");
        } catch (error) {
            queuedMessage = null;
        }

        if (queuedMessage && typeof toastMagic !== "undefined") {
            toastMagic.success(queuedMessage);
        }
    });
}

$(".currency-change").on("click", function () {
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
        },
    });
    $.ajax({
        type: "POST",
        url: $(this).data("currency-route") || $("#currency-route").data("currency-route"),
        data: {
            currency_code: $(this).data("currency-code"),
        },
        beforeSend: function () {
            $("#loading").addClass("d-grid");
        },
        success: function (data) {
            queueLocaleSwitchToast(data.message);
            location.reload();
        },
        complete: function () {
            $("#loading").removeClass("d-grid");
        },
    });
});

if (!$(document).data("language-switch-bound")) {
    $(document).data("language-switch-bound", true);

    $(".change-language").on("click", function () {
        $.ajaxSetup({
            headers: {
                "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
            },
        });
        $.ajax({
            type: "POST",
            url: $(this).data("action"),
            data: {
                language_code: $(this).data("language-code"),
            },
            beforeSend: function () {
                $("#loading").addClass("d-grid");
            },
            success: function (data) {
                queueLocaleSwitchToast(data.message);
                location.reload();
            },
            error: function () {
                location.reload();
            },
            complete: function () {
                $("#loading").removeClass("d-grid");
            },
        });
    });
}

document.addEventListener("keydown", function (event) {
    const input = event.target;

    if (!input.classList.contains("only-number-input-with-decimal-point")) {
        return;
    }
    if (
        event.key === "Backspace" ||
        event.key === "Delete" ||
        event.key === "ArrowLeft" ||
        event.key === "ArrowRight" ||
        event.key === "Tab"
    ) {
        return;
    }
    if (event.key === "." && input.value.includes(".")) {
        event.preventDefault();
        return;
    }
    if (!/^[0-9.]$/.test(event.key)) {
        event.preventDefault();
    }
});

function cartQuantityInitialize() {
    $(".btn-number").click(function (e) {
        e.preventDefault();

        const fieldName = $(this).attr("data-field");
        const type = $(this).attr("data-type");
        const productType = $(this).attr("product-type");
        let input = $("input[name='" + fieldName + "']");
        let currentVal = parseInt(input.val());

        if (!isNaN(currentVal)) {
            if (type === "minus") {
                if (currentVal > input.attr("min")) {
                    input.val(currentVal - 1).change();
                }
                if (parseInt(input.val()) === parseInt(input.attr("min"))) {
                    $(this).attr("disabled", true);
                }
            } else if (type === "plus") {
                if (
                    currentVal < input.attr("max") ||
                    productType === "digital"
                ) {
                    input.val(currentVal + 1).change();
                }

                if (
                    parseInt(input.val()) === parseInt(input.attr("max")) &&
                    productType === "physical"
                ) {
                    $(this).attr("disabled", true);
                }
            }
        } else {
            input.val(0);
        }
    });
    const inputNumber = $(".input-number");
    inputNumber.focusin(function () {
        $(this).data("oldValue", $(this).val());
    });

    inputNumber.change(function () {
        const productType = $(this).attr("product-type");
        const minValue = parseInt($(this).attr("min"));
        const maxValue = parseInt($(this).attr("max"));
        const valueCurrent = parseInt($(this).val());

        const name = $(this).attr("name");
        if (valueCurrent >= minValue) {
            $(
                ".btn-number[data-type='minus'][data-field='" + name + "']"
            ).removeAttr("disabled");
        } else {
            Swal.fire({
                icon: "error",
                title: "Cart",
                text: "Sorry, the minimum order quantity does not match",
            });
            $(this).val($(this).data("oldValue"));
        }
        if (productType === "digital" || valueCurrent <= maxValue) {
            $(
                ".btn-number[data-type='plus'][data-field='" + name + "']"
            ).removeAttr("disabled");
        } else {
            Swal.fire({
                icon: "error",
                title: "Cart",
                text: "Sorry, stock limit exceeded.",
            });
            $(this).val($(this).data("oldValue"));
        }
    });
    inputNumber.keydown(function (e) {
        if (
            $.inArray(e.keyCode, [46, 8, 9, 27, 13, 190]) !== -1 ||
            (e.keyCode === 65 && e.ctrlKey === true) ||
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
    });
}

$(window).on("load", function () {
    renderProductCardIconFunctionality();
    renderOfferBarFunction(".offer-bar");
});

function renderOfferBarFunction(sectionSelector) {
    let hideUntil = localStorage.getItem("offerBarHideUntil");
    if (!hideUntil) {
        return;
    }
    if (Date.now() < hideUntil) {
        $(sectionSelector).hide();
    } else {
        localStorage.removeItem("offerBarHideUntil");
        $(sectionSelector).show();
    }
}

function renderProductCardIconFunctionality() {
    $('.get-quick-view').off('click.quickView').on('click.quickView', function () {
        let productId = $(this).data("product-id");
        $.get({
            url: $(this).data("action"),
            dataType: "json",
            data: {
                product_id: productId,
            },
            beforeSend: function () {
                $("#loading").addClass("d-grid");
            },
            success: function (data) {
                $("#quickViewModal_content").empty().html(data.view);
                $("#quickViewModal").modal("show");
                quickViewDefaultFunctionality();
                addToWishList();
            },
            complete: function () {
                $("#loading").removeClass("d-grid");
            },
        });
    });
    addToCompare();
    addToWishList();
}

function addToWishList() {
    $('.add-to-wishlist').off('click.wishlist').on('click.wishlist', function () {
        let productId = $(this).data("product-id");
        $.ajaxSetup({
            headers: {
                "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
            },
        });

        $.ajax({
            url: $(this).data("action"),
            method: "POST",
            data: {
                product_id: productId,
            },
            success: function (data) {
                let wishlistCountStatus = $(".wishlist_count_status");
                if (data.value === 1) {
                    toastMagic.success(data.success);
                    $(`.wishlist-${productId}`).addClass(
                        "wishlist_icon_active"
                    );
                    wishlistCountStatus.html(
                        parseInt(wishlistCountStatus.html()) + 1
                    );
                } else if (data.value === 2) {
                    $(`.wishlist-${productId}`).removeClass(
                        "wishlist_icon_active"
                    );
                    wishlistCountStatus.html(
                        parseInt(wishlistCountStatus.html()) - 1
                    );
                    toastMagic.success(data.error);
                } else {
                    toastMagic.error(data.error);
                    $("#quickViewModal").modal("hide");
                    $("#loginModal").modal("show");
                }
            },
        });
    });
}

function addToCompare() {
    $('.add-to-compare').off('click.compare').on('click.compare', function () {
        $.ajaxSetup({
            headers: {
                "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
            },
        });
        let productId = $(this).data("product-id");
        $.ajax({
            url: $(this).data("action"),
            method: "POST",
            data: {
                product_id: productId,
            },
            beforeSend: function () {
                $("#loading").addClass("d-grid");
            },
            success: function (data) {
                if (data.value === 1) {
                    toastMagic.success(data.success);
                    $(`.compare_list_icon_active`)
                        .removeClass("compare_list_icon_active")
                        .blur();
                    $(".compare_list_count_status").html(data.count);

                    $.each(data.compare_product_ids, function (key, id) {
                        $(`.compare_list-${id}`)
                            .addClass("compare_list_icon_active")
                            .blur();
                    });
                } else if (data.value === 2) {
                    $(`.compare_list_icon_active`)
                        .removeClass("compare_list_icon_active")
                        .blur();
                    $.each(data.compare_product_ids, function (key, id) {
                        $(`.compare_list-${id}`)
                            .addClass("compare_list_icon_active")
                            .blur();
                    });
                    $(".compare_list_count_status").html(data.count);
                    toastMagic.success(data.error);
                } else if (data.value === 3) {
                    toastMagic.error(data.error);
                } else {
                    toastMagic.error(data.error);
                    $("#quickViewModal").modal("hide");
                    $("#loginModal").modal("show");
                }
            },
            complete: function () {
                $("#loading").removeClass("d-grid");
            },
        });
    });
}

function focusPreviewImageByColor() {
    $(".focus-preview-image-by-color").on("click", function () {
        let slideId = $(this).data("slide-id");
        let swiper_slide = new Swiper(".quickviewSlider2 .swiper-wrapper", {
            spaceBetween: 0,
        });
        let slides = swiper_slide.$el.children();
        let slideIndex = -1;
        slides.each(function (index, slide) {
            if (index.getAttribute("id") === slideId) {
                slideIndex = slide;
                return false;
            }
        });
        if (slideIndex !== -1) {
            swiper_slide = new Swiper(".quickviewSlider2", { spaceBetween: 0 });
            swiper_slide.slideTo(slideIndex, 200, false);
        }

        $(".color_variants").removeClass("color_variant_active");
        $(`#color_variants_${slideId}`).addClass("color_variant_active");
    });
}
focusPreviewImageByColor();

$(".easyzoom").each(function () {
    $(this).easyZoom();
});

$(".slider-thumb-img-preview").on("click", function () {
    let thumbKey = $(this).data("thumb-key");
    let mySwiper = new Swiper(".quickviewSlider2", {
        pagination: {
            clickable: true,
        },
        navigation: {
            nextEl: ".swiper-button-next",
            prevEl: ".swiper-button-prev",
        },
    });
    let targetSlide = $(`.${thumbKey}`);
    let slideIndex = targetSlide.index();
    mySwiper.slideToLoop(slideIndex, 300, false);
});

function addCompareList(product_id, action_url) {
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
        },
    });

    $.ajax({
        url: action_url,
        method: "POST",
        data: {
            product_id,
        },
        beforeSend: function () {
            $("#loading").addClass("d-grid");
        },
        success: function (data) {
            if (parseInt(data.value) === 1) {
                toastMagic.success(data.success);
                $(`.compare_list_icon_active`)
                    .removeClass("compare_list_icon_active")
                    .focusout();
                $(".compare_list_count_status").html(data.count);

                $.each(data.compare_product_ids, function (key, id) {
                    $(`.compare_list-${id}`)
                        .addClass("compare_list_icon_active")
                        .focusout();
                });
            } else if (parseInt(data.value) === 2) {
                $(`.compare_list_icon_active`)
                    .removeClass("compare_list_icon_active")
                    .focusout();
                $.each(data.compare_product_ids, function (key, id) {
                    $(`.compare_list-${id}`)
                        .addClass("compare_list_icon_active")
                        .focusout();
                });
                $(".compare_list_count_status").html(data.count);
                toastMagic.success(data.error);
            } else {
                toastMagic.error(data.error);
                $("#quickViewModal").modal("hide");
                $("#loginModal").modal("show");
            }
        },
        complete: function () {
            $("#loading").removeClass("d-grid");
        },
    });
}
function shareOnSocialMedia() {
    $(".share-on-social-media").on("click", function () {
        let social = $(this).data("social-media-name");
        let url = $(this).data("action");
        let width = 600,
            height = 400,
            left = (screen.width - width) / 2,
            top = (screen.height - height) / 2;
        window.open(
            "https://" + social + encodeURIComponent(url),
            "Popup",
            "toolbar=0,status=0,width=" +
                width +
                ",height=" +
                height +
                ",left=" +
                left +
                ",top=" +
                top
        );
    });
}
shareOnSocialMedia();

function checkAddToCartValidity(formSelector = ".add-to-cart-details-form") {
    let names = {};
    $(formSelector).find("input:radio").each(function () {
        names[$(this).attr("name")] = true;
    });
    let count = 0;
    $.each(names, function () {
        count++;
    });
    return parseInt($(formSelector).find("input:radio:checked").length) === count;
}

function getStockCheckOnVariantPrice(formSelector = ".add-to-cart-details-form") {
    const productQty = $(formSelector).find(".product_quantity__qty");
    const minValue = parseInt(productQty.attr("min"));
    const maxValue = parseInt(productQty.attr("max"));
    const valueCurrent = parseInt(productQty.val());

    if (minValue >= valueCurrent) {
        productQty.val(minValue);
        try {
            if (productQty.data("details-page")) {
                productQty.parent().find(".quantity__minus").html('<i class="bi bi-dash"></i>');
            } else {
                productQty.parent().find(".quantity__minus").html('<i class="bi bi-trash3-fill text-danger fs-10"></i>');
            }
        } catch (e) {
            productQty.parent().find(".quantity__minus").html('<i class="bi bi-trash3-fill text-danger fs-10"></i>');
        }
    } else {
        productQty.parent().find(".quantity__minus").html('<i class="bi bi-dash"></i>');
    }
}

$(".quantity__plus").on("click", function () {
    if ($(this).data("prevent") !== true) {
        let $qty = $(this).parent().find("input");
        let currentVal = parseInt($qty.val());
        if (!isNaN(currentVal)) {
            $qty.val(currentVal + 1);
        }
        if (currentVal >= $qty.attr("max") - 1) {
            $(this).attr("disabled", true);
        }
    }
    let parentForm = $(this).data("form");
    getVariantPrice(parentForm ?? ".add-to-cart-details-form");
});
$(".quantity__minus").on("click", function () {
    let parentForm = $(this).data("form") ?? ".add-to-cart-details-form";
    if ($(this).data("prevent") !== true) {
        let $qty = $(this).parent().find("input");
        let currentVal = parseInt($qty.val());
        if (!isNaN(currentVal) && currentVal > 1) {
            $qty.val(currentVal - 1);
        }
        if (currentVal < $qty.attr("max")) {
            $(parentForm).find(".quantity__plus").removeAttr("disabled", true);
        }
    }
    getVariantPrice(parentForm);
});

$(".add-to-cart-details-form").on("submit", function (e) {
    e.preventDefault();
});

$(".add-to-cart-details-form input").on("change", function () {
    getVariantPrice(".add-to-cart-details-form");
});

$(".add-to-cart-sticky-form input").on("change", function () {
    getVariantPrice(".add-to-cart-sticky-form");
});

function quickViewDefaultFunctionality() {
    cartQuantityInitialize();
    addToCartOnclick();
    buyNow();
}
quickViewDefaultFunctionality();

function addToCartOnclick() {
    $(".product-add-to-cart-button").on("click", function () {
        let parentElement = $(this).closest('.product-cart-option-container');
        let productCartForm = parentElement.find('.addToCartDynamicForm');
        addToCart(productCartForm ?? $(".add-to-cart-details-form"));
    });
}

function buyNow() {
    $(".product-buy-now-button").off("click").on("click", function () {
        $('.product-details-sticky-section').removeClass('active');
        let redirectStatus = $(this).data("auth");
        let url = $(this).data("route");
        let parentElement = $(this).closest('.product-cart-option-container');
        let productCartForm = parentElement.find('.addToCartDynamicForm');
        addToCart(productCartForm ?? $(".add-to-cart-details-form"), redirectStatus, url);
        if (redirectStatus === false) {
            $("#quickViewModal").modal("hide");
            $("#loginModal").modal("show");
            toastMagic.warning($(".login-warning").data("login-warning-message"));
        }
    });
}

function hideProductDetailsStickySection() {
    $('html, body').animate({ scrollTop: 0 }, 'slow');
    setTimeout(() => {
        $('.product-details-sticky-section').removeClass('active');
    })
}

function addToCart(formSelector, redirectToCheckout = false, url = null) {
    if (checkValidityForVariantPrice(formSelector)) {
        $.ajaxSetup({
            headers: {
                "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
            },
        });

        let existCartItem = $('.product-exist-in-cart-list[name="key"]').val();
        let formActionUrl = $(formSelector).attr("action");
        if (existCartItem !== "" && !redirectToCheckout) {
            formActionUrl = $("#update_quantity_url").data("url");
        }

        $.post({
            url: formActionUrl,
            data: $(formSelector).serializeArray().concat({
                    name: "buy_now",
                    value: redirectToCheckout ? 1 : 0,
                }),
            beforeSend: function () {},
            success: function (response) {
                if (response.status === 2) {
                    hideProductDetailsStickySection()
                    $("#buyNowModal-body").html(
                        response.shippingMethodHtmlView
                    );
                    $("#quickViewModal").modal("hide");
                    $("#buyNowModal").modal("show");
                    return false;
                }

                if (response.status === 1) {
                    updateNavCart();
                    toastMagic.success(response.message);

                    let actionAddToCartBtn = $(".product-add-to-cart-button");
                    if (response.in_cart_key) {
                        $('.product-exist-in-cart-list[name="key"]').val(response.in_cart_key);
                        actionAddToCartBtn.html(actionAddToCartBtn.data("update"));
                    }

                    if (redirectToCheckout?.toString() === 'true' && response.redirect_to_url) {
                        setTimeout(function () {
                            location.href = response.redirect_to_url;
                        }, 100);
                    } else if (redirectToCheckout === true) {
                        setTimeout(function () {
                            location.href = url;
                        }, 100);
                    }
                    $("#quickViewModal").modal("hide");
                    return false;
                } else if (response.status === 0) {
                    toastMagic.warning(response.message);
                    return false;
                }
            },
            complete: function () {},
        });
    } else if (parseInt($(formSelector).find("input[name=quantity]").val()) === 0) {
        toastMagic.warning($(formSelector).data("outofstock"));
    } else {
        toastMagic.info($(formSelector).data("errormessage"));
    }
}

function updateNavCart(retryOnFailure = true) {
    let url = $("#update_nav_cart_url").data("url");
    $.post(
        url,
        {
            _token: $('meta[name="_token"]').attr("content"),
        },
        function (response) {
            $("#cart_items").html(response.data);
            $("#mobile_app_bar").html(response.mobile_nav);
            updateCart();
        }
    ).fail(function (xhr) {
        if (retryOnFailure && xhr.status !== 419) {
            setTimeout(function () {
                updateNavCart(false);
            }, 1000);
        }
    });
}
$('.add-all-to-cart').on('click', function (e) {
    e.preventDefault();
    let actionUrl = $(this).data('action');
    let items = $(this).data('items');
    if (typeof items === 'string') {
        items = JSON.parse(items);
    }
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
        },
    });
    $.ajax({
        url: actionUrl,
        type: 'POST',
        data: { items: items },
        success: function (response) {
            updateNavCart();
            if (response.success) {
                toastMagic.success(response.message);
            }
        },
        error: function (xhr) {
            toastMagic.error("Something went wrong");
            console.error(xhr.responseText);
        }
    });
});

$('.add-to-cart-from-wishlist').on('click', function (e) {
   e.preventDefault();
    let actionUrl = $(this).data('action');
    let id = $(this).data('id');
    let quantity = $(this).data('quantity');
    let product_variation_code = $(this).data('product_variation_code');
    let key = $(this).data('key');
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
        },
    });
    $.ajax({
        url: actionUrl,
        type: 'POST',
        data: {
            id: id,
            quantity: quantity,
            product_variation_code: product_variation_code,
            key: key,
        },
        success: function (response) {
            updateNavCart();
            if (response.status) {
                toastMagic.success(response.message);
            }else{
                toastMagic.error(response.message);
            }
        },
        error: function (xhr) {
            toastMagic.error("Something went wrong");
            console.error(xhr.responseText);
        }
    });

});
function removeFromCart(key) {
    let cart_quantity_of = $(`#cart_quantity_of_${key}`).val();
    let url = $("#remove_from_cart_url").data("url");
    if (cart_quantity_of === 1) {
        $.post(
            url,
            {
                _token: $('meta[name="_token"]').attr("content"),
                key: key,
            },
            function (response) {
                updateNavCart();
                toastMagic.info(response.message);
                let segment_array = window.location.pathname.split("/");
                let segment = segment_array[segment_array.length - 1];
                if (
                    segment === "checkout-payment" ||
                    segment === "checkout-details"
                ) {
                    location.reload();
                }
            }
        );
    } else {
        let $qty = $(this).parent().find("input");
        let currentVal = parseInt($qty.val());
        if (!isNaN(currentVal) && currentVal > 1) {
            $qty.val(currentVal - 1);
        }
        if (currentVal < $qty.attr("max")) {
            $(".quantity__plus").removeAttr("disabled", true);
        }
        let qty = $(this);
        if (qty.val() === 1) {
            qty.siblings(".quantity__minus").html(
                '<i class="bi bi-trash3-fill text-danger fs-10"></i>'
            );
        } else {
            qty.siblings(".quantity__minus").html('<i class="bi bi-dash"></i>');
        }
    }
}

function updateCart() {
    $(".cart-quantity-update").on("click", function () {
        let cartId = $(this).data("cart-id");
        let productId = $(this).data("product-id");
        let value = $(this).data("value");
        let event = $(this).data("event");
        updateCartQuantity(cartId, productId, value, event);
    });
    $(".cart-quantity-update-input").on("change", function () {
        let cartId = $(this).data("cart-id");
        let productId = $(this).data("product-id");
        let value = $(this).data("value");
        updateCartQuantity(cartId, productId, value);
    });
}
updateCart();
function updateCartQuantity(cartId, productId, action, event) {
    let removeUrl = $("#remove_from_cart_url").data("url");
    let updateQuantityQrl = $("#update_quantity_url").data("url");
    let token = $('meta[name="_token"]').attr("content");
    let cartQuantity = $(`.cart_quantity_of_${cartId}`);
    let productQyt = parseInt(cartQuantity.val()) + parseInt(action);
    let segmentArray = window.location.pathname.split("/");
    let segment = segmentArray[segmentArray.length - 1];

    if (cartQuantity.val() > cartQuantity.data("current-stock")) {
        cartItemRemoveFunction(removeUrl, token, cartId, segment);
        return false;
    }

    if (
        parseInt(cartQuantity.val()) === parseInt(cartQuantity.data("min")) &&
        event === "minus"
    ) {
        cartItemRemoveFunction(removeUrl, token, cartId, segment);
    } else {
        if (cartQuantity.val() < cartQuantity.data("min")) {
            let minValue = cartQuantity.data("min");
            toastMagic.error(
                "Minimum order quantity cannot be less than" + minValue
            );
            cartQuantity.val(minValue);
            updateCartQuantity(cartId, productId, action, event);
        } else {
            $(`.cart_quantity_${cartId}`).html(productQyt);
            cartQuantity.empty().val(productQyt);
            $.post(
                updateQuantityQrl,
                {
                    _token: token,
                    key: cartId,
                    product_id: productId,
                    quantity: productQyt,
                },
                function (response) {
                    if (response["status"] === 0) {
                        toastMagic.error(response["message"]);
                    } else {
                        toastMagic.success(response["message"]);
                    }
                    let cartQuantityMinus = $(`.cart_quantity__minus${cartId}`);
                    parseInt(response["qty"]) <= 1
                        ? cartQuantityMinus.html(
                              '<i class="bi bi-trash3-fill text-danger fs-10"></i>'
                          )
                        : cartQuantityMinus.html('<i class="bi bi-dash"></i>');

                    cartQuantityMinus.val(response["qty"]);
                    $(`.cart_quantity_${cartId}`).html(response["qty"]);
                    $(".cart_total_amount").html(response.total_price);
                    $(`.discount_price_of_${cartId}`).html(
                        response["discount_price"]
                    );
                    $(`.quantity_price_of_${cartId}`).html(
                        response["quantity_price"]
                    );
                    if (
                        parseInt(response["qty"]) === cartQuantity.data("min")
                    ) {
                        cartQuantity
                            .parent()
                            .find(".quantity__minus")
                            .html(
                                '<i class="bi bi-trash3-fill text-danger fs-10"></i>'
                            );
                    } else {
                        cartQuantity
                            .parent()
                            .find(".quantity__minus")
                            .html('<i class="bi bi-dash"></i>');
                    }
                    if (
                        segment === "shop-cart" ||
                        segment === "checkout-payment" ||
                        segment === "checkout-details"
                    ) {
                        location.reload();
                    }
                }
            );
        }
    }
}

function getUpdateProductAddUpdateCartBtn(response) {
    try {
        let productInfo = $(".product-generated-variation-code");
        let productVariantExist = false;

        response?.cartList?.map(function (item, index) {
            if (
                productInfo.data("product-id") == item?.id &&
                productInfo.val() == item?.variant
            ) {
                productVariantExist = true;
            }
        });

        if (!productVariantExist) {
            let actionAddToCartBtn = $(".add-to-cart");
            actionAddToCartBtn.html(actionAddToCartBtn.data("add"));
            $('.product-exist-in-cart-list[name="key"]').val("");
        }
    } catch (e) {}
}

function cartItemRemoveFunction(removeUrl, token, cartId, segment) {
    $.post(
        removeUrl,
        {
            _token: token,
            key: cartId,
        },
        function (response) {
            updateNavCart();
            toastMagic.info(response.message);

            getUpdateProductAddUpdateCartBtn(response);

            if (
                segment === "shop-cart" ||
                segment === "checkout-payment" ||
                segment === "checkout-details"
            ) {
                location.reload();
            }
        }
    );
}

function checkValidityForVariantPrice(formSelector) {
    return $(formSelector).find("input[name=quantity]").val() > 0 && checkAddToCartValidity(formSelector);
}

let checkFirstTimeVariant = true;
function getVariantPrice(formSelector = ".add-to-cart-details-form") {
    getStockCheckOnVariantPrice(formSelector);

    if (checkValidityForVariantPrice(formSelector)) {
        $.ajaxSetup({
            headers: {
                "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
            },
        });

        let qty_val = $(".product_quantity__qty").val();
        $.ajax({
            type: "POST",
            url: $("#route-cart-variant-price").data("url"),
            data: $(formSelector).serializeArray(),
            success: function (response) {
                updateProductDetailsTopSection(".add-to-cart-details-form",response);
                updateProductDetailsBottomSection('.add-to-cart-sticky-form', response);
                if (formSelector === '.add-to-cart-sticky-form' || checkFirstTimeVariant) {
                    checkFirstTimeVariant = false;
                }
                if (response.quantity > qty_val) {
                    $(formSelector).find(".single-quantity-plus").removeAttr("disabled", true);
                    $(formSelector).find(".single-quantity-minus").removeAttr("disabled", true);
                    $(formSelector).find(".product_quantity__qty").attr("max", response.quantity);
                } else {
                    if (response.quantity < qty_val) {
                        $(formSelector).find(".single-quantity-plus").attr("disabled", true);
                        $(formSelector).find(".single-quantity-minus").attr("disabled", true);
                    } else if (response.quantity <= 0) {
                        const productQty = $(formSelector).find(".product_quantity__qty");
                        productQty.val(parseInt(productQty.attr("min")));
                    } else {
                        $(formSelector).find(".product_quantity__qty").attr("max", response.quantity);
                    }
                }
            },
        });
    }
}

function updateProductDetailsTopSection(formSelector, response) {
    console.log("top section", response);
    $(".add-to-cart-details-form").find(".product-details-chosen-price-section").removeClass("d-none");
    $(".add-to-cart-details-form").find(".product-details-chosen-price-amount").html(response?.price);
    $(".add-to-cart-details-form").find(".product-details-stock-qty").html(response?.quantity);

    if (response?.product_type?.toString() === 'physical') {
        let productRestockRequestButton = $(".add-to-cart-details-form").find(".product-restock-request-button");
        if (response?.quantity <= 0) {
            $(".add-to-cart-details-form").find(".product-restock-request-section").show();
            productRestockRequestButton.removeAttr('disabled');
            $(".add-to-cart-details-form").find(".product-add-and-buy-section").hide().removeClass('d-flex');
        } else {
            $(".add-to-cart-details-form").find(".product-restock-request-section").hide();
            $(".add-to-cart-details-form").find(".product-add-and-buy-section").show().addClass('d-flex');
        }
        if (response?.restock_request_status) {
            productRestockRequestButton.html(productRestockRequestButton.data('requested'));
            productRestockRequestButton.attr('disabled', true);
        } else {
            productRestockRequestButton.html(productRestockRequestButton.data('default'));
        }
    }

    $(".add-to-cart-details-form").find(".product-details-cart-qty").val(response?.in_cart_quantity);
    $(".add-to-cart-details-form").find(".product-details-cart-qty").attr("max", response?.quantity);
    $(".add-to-cart-details-form").find(".product-generated-variation-code").val(response?.variation_code);
    $(".add-to-cart-details-form").find(".product-generated-variation-text").text(response?.variation_code);

    if ($(".add-to-cart-details-form").find(".product-details-cart-qty").attr("min") < parseFloat($(".add-to-cart-details-form").find(".product-details-cart-qty").val())) {
        setTimeout(() => {
            $(".add-to-cart-details-form").find(".btn-number[data-type='minus'][data-field='quantity']").removeAttr("disabled");
        }, 1000);
    } else {
        $(".add-to-cart-details-form").find(".btn-number[data-type='minus'][data-field='quantity']").attr("disabled", true);
    }

    $(".add-to-cart-details-form").find(".discounted-unit-price").html(response?.discounted_unit_price);
    $(".add-to-cart-details-form").find(".product-total-unit-price").html(response?.discount_amount > 0 ? response?.total_unit_price : "");

    let actionAddToCartBtn = $(".add-to-cart-details-form").find(".product-add-to-cart-button");
    if (response?.in_cart_status === 1) {
        $(".add-to-cart-details-form").find('.product-exist-in-cart-list[name="key"]').val(response?.in_cart_key);
        actionAddToCartBtn.html(actionAddToCartBtn.data("update"));
    } else {
        $(".add-to-cart-details-form").find('.product-exist-in-cart-list[name="key"]').val(response?.in_cart_key);
        actionAddToCartBtn.html(actionAddToCartBtn.data("add"));
    }

    if (response?.discount_amount > 0) {
        if (response?.discount_type === 'flat') {
            $(".add-to-cart-details-form").find(".discounted_badge").html(`${response?.discount}`);
        } else {
            $(".add-to-cart-details-form").find(".discounted_badge").html(`- ${response?.discount}`);
        }
        $(".add-to-cart-details-form").find(".discounted-badge-element").removeClass('d-none');
    } else {
        $(".add-to-cart-details-form").find(".discounted-badge-element").addClass('d-none');
    }
}

function updateProductDetailsBottomSection(formSelector, response) {
    console.log("bottom section", response);
    let productDetailsStickySection = $(".product-details-sticky-section");
    $(".product-details-chosen-price-amount").text(response?.price);
    $(".add-to-cart-sticky-form .product_quantity__qty").val(response?.in_cart_quantity).attr("max", response?.quantity);
    productDetailsStickySection.find(".discounted-unit-price").html(response?.discounted_unit_price);
    productDetailsStickySection.find(".product-total-unit-price").html(response?.discount_amount > 0 ? response?.total_unit_price : "");
    productDetailsStickySection.find(".product-details-sticky-color-name").html(response?.color_name ? `(${response?.color_name})` : "");

    productDetailsStickySection.find(".product-generated-variation-code").val(response?.variation_code);
    productDetailsStickySection.find(".product-generated-variation-text").text(response?.variation_code);

    if (response?.discount_amount > 0) {
        productDetailsStickySection.find(".discounted_badge").html(`- ${response?.discount}`);
        productDetailsStickySection.find(".discounted-badge-element").removeClass("d-none");
    } else {
        productDetailsStickySection.find(".discounted-badge-element").addClass("d-none");
    }

    let actionAddToCartBtn = $(".add-to-cart-sticky-form .product-add-to-cart-button");
    if (response?.in_cart_status === 1) {
        actionAddToCartBtn.html(actionAddToCartBtn.data("update"));
    } else {
        actionAddToCartBtn.html(actionAddToCartBtn.data("add"));
    }

    if (response?.product_type?.toString() === "physical") {
        let productRestockRequestButton = $(".add-to-cart-sticky-form .product-restock-request-button");
        if (response?.quantity <= 0) {
            $(".add-to-cart-sticky-form .product-restock-request-section").show();
            productRestockRequestButton.removeAttr("disabled");
            $(".add-to-cart-sticky-form .product-add-and-buy-section").hide().removeClass("d-flex");
        } else {
            $(".add-to-cart-sticky-form .product-restock-request-section").hide();
            $(".add-to-cart-sticky-form .product-add-and-buy-section").show().addClass("d-flex");
        }
        if (response?.restock_request_status) {
            productRestockRequestButton.html(productRestockRequestButton.data("requested"));
            productRestockRequestButton.attr("disabled", true);
        } else {
            productRestockRequestButton.html(productRestockRequestButton.data("default"));
        }
    }
}
document.addEventListener('change', function(e){
    const t = e.target;
    if (t.matches('input[type="radio"][name="color"], input[type="radio"][name^="choice_"]')) {
        const val = (t.value || '').toLowerCase();
        const name = t.name;
        const isSticky = t.id && t.id.startsWith('sticky-');

        let selector;
        if (isSticky) {
            selector = 'input[type="radio"][name="' + name + '"]:not([id^="sticky-"])';
        } else {
            selector = 'input[id^="sticky-"][name="' + name + '"]';
        }
        let match = Array.from(document.querySelectorAll(selector)).find(i => (i.value || '').toLowerCase() === val);
        if (!match && name === "color" && !isSticky) {
            const code = val.replace('#','');
            match = document.querySelector('input[id^="sticky-"][id$="-color-' + code + '"]');
        }
        if (match) match.checked = true;
    }

    if (t.matches('.product_quantity__qty')) {
        const isSticky = t.closest('.add-to-cart-sticky-form') !== null;
        const newValue = t.value;

        if (isSticky) {
            $('.add-to-cart-details-form .product_quantity__qty').val(newValue);
        } else {
            $('.add-to-cart-sticky-form .product_quantity__qty').val(newValue);
        }
    }
});
$("#contact_with_seller_form").on("submit", function (e) {
    e.preventDefault();
    let messages_form = $(this);
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
        },
    });

    $.ajax({
        type: "post",
        url: messages_form.attr("action"),
        data: messages_form.serialize(),
        success: function () {
            const contactWithSellerFrom = $("#contact_with_seller_form");
            toastMagic.success(contactWithSellerFrom.data("success-message"));
            contactWithSellerFrom.trigger("reset");
            $("#contact_sellerModal").modal("hide");
        },
    });
});

let loadReviewCount = 1;
let checkAllReviewData = 0;
let seeMoreReviewInProductDetails = 0;

function loadReview() {
    let seeMoreDetails = $(".see-more-details-review");
    let productId = seeMoreDetails.data("product-id");
    let onerror = seeMoreDetails.data("onerror");
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
        },
    });
    $.ajax({
        type: "post",
        url: seeMoreDetails.data("action"),
        data: {
            product_id: productId,
            offset: loadReviewCount,
        },
        success: function (data) {
            $("#product-review-list").append(data.productReview);
            renderCustomImagePopup();
            if (data.not_empty === 0 && checkAllReviewData === 0) {
                checkAllReviewData = 1;
                toastMagic.info(onerror);
            }

            if (data.checkReviews === 0) {
                if (
                    data.not_empty === 0 &&
                    !seeMoreDetails
                        .parent()
                        .siblings(".details-content-wrap")
                        .hasClass("custom-height")
                ) {
                    seeMoreDetails.html(
                        $("#all-msg-container").data("afterextend")
                    );
                    seeMoreDetails.addClass("view_checked");
                    $(".show-more--content").removeClass("active");
                    seeMoreReviewInProductDetails = 2;
                }
            }
        },
    });
    loadReviewCount++;
}

$("#see-more").on("click", function () {
    let seeMoreDetails = $(".see-more-details-review");
    if (
        seeMoreReviewInProductDetails === 0 ||
        seeMoreReviewInProductDetails === 2
    ) {
        seeMoreReviewInProductDetails =
            seeMoreReviewInProductDetails === 0 ? 1 : 2;
        let showMoreContent = $(".show-more--content");
        if (
            seeMoreDetails
                .parent()
                .siblings(".details-content-wrap")
                .hasClass("custom-height")
        ) {
            seeMoreDetails
                .parent()
                .siblings(".details-content-wrap")
                .removeClass("custom-height");
            showMoreContent.removeClass("active");
            seeMoreReviewInProductDetails === 2
                ? seeMoreDetails.html(
                      $("#all-msg-container").data("afterextend")
                  )
                : console.log(seeMoreReviewInProductDetails);
        } else {
            seeMoreDetails
                .parent()
                .siblings(".details-content-wrap")
                .addClass("custom-height");
            seeMoreReviewInProductDetails === 2
                ? seeMoreDetails.html($("#all-msg-container").data("seemore"))
                : console.log(seeMoreReviewInProductDetails);
        }
    } else {
        loadReview();
    }
});

function sortByfilterBy(value = null, ratings = null) {
    console.log($("#offer_type").val())
    let sort_by_value = value;
    if (value === null) {
        sort_by_value = $("#sort-by-list li.selected").first().data("value");
    }
    $.get({
        url: $("#filter-url").data("url"),
        data: {
            id: $("#data_id").val(),
            name: $("#data_name").val(),
            data_from: $("#data_from").val(),
            offer_type: $("#offer_type").val(),
            min_price: $("#price_rangeMin").val(),
            max_price: $("#price_rangeMax").val(),
            sort_by: sort_by_value,
            ratings: ratings,
        },
        dataType: "json",
        beforeSend: function () {
            $("#loading").addClass("d-grid");
        },
        success: function (response) {
            $("#ajax-products-view").html(response?.html_products);
        },
        complete: function () {
            $("#loading").removeClass("d-grid");
        },
    });
}

$(".filter-by-rating").on("click", function () {
    let rating = $(this).data("rating");
    $.get({
        url: $("#filter-url").data("url"),
        data: {
            id: $("#data_id").val(),
            name: $("#data_name").val(),
            data_from: $("#data_from").val(),
            ratings: rating,
        },
        dataType: "json",
        beforeSend: function () {
            $("#loading").addClass("d-grid");
        },
        success: function (response) {
            $("#ajax-products-view").html(response?.html_products);
        },
        complete: function () {
            $("#loading").removeClass("d-grid");
        },
    });
});

$(".product-view-option input[name=product_view]").on("change", function () {
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
        },
    });
    $.ajax({
        type: "POST",
        url: $("#product-view-style-url").data("url"),
        data: {
            value: $(this).val(),
        },
        success: function (response) {},
    });
});

$("#max_price, #min_price").on("keyup", function () {
    let filter_rangeOne = $('input[name="rangeOne"]'),
        filter_rangeTwo = $('input[name="rangeTwo"]'),
        inclRange = $(".incl-range");
    const minPrice = $("#min_price");
    const maxPrice = $("#max_price");
    const priceRangeMax = $("#price_rangeMax");
    $("#price_rangeMin").val(minPrice.val());
    priceRangeMax.val(maxPrice.val());
    $("#data_min_price").val(minPrice.val());
    $("#data_max_price").val(maxPrice.val());
    if (parseInt(filter_rangeOne.val()) > parseInt(filter_rangeTwo.val())) {
        inclRange.css({
            "inline-size":
                ((filter_rangeOne.val() - filter_rangeTwo.val()) /
                    priceRangeMax.attr("max")) *
                    100 +
                "%",
            "inset-inline-start":
                (filter_rangeTwo.val() / priceRangeMax.attr("max")) * 100 + "%",
        });
    } else {
        inclRange.css({
            "inline-size":
                ((filter_rangeTwo.val() - filter_rangeOne.val()) /
                    priceRangeMax.attr("max")) *
                    100 +
                "%",
            "inset-inline-start":
                (filter_rangeOne.val() / priceRangeMax.attr("max")) * 100 + "%",
        });
    }
});

$(".custom_common_nav")
    .find(".has-sub-item div span")
    .on("click", function (event) {
        event.preventDefault();
        $(this).parent().parent(".has-sub-item").toggleClass("sub-menu-opened");
        if ($(this).parent().siblings("ul").hasClass("open")) {
            $(this).parent().siblings("ul").removeClass("open").slideUp("200");
        } else {
            $(this).parent().siblings("ul").addClass("open").slideDown("200");
        }
    });

$(".btn_products_aside_categories").on("click", function () {
    $(".products_aside_categories").css("overflow", "auto");
    $(".btn_products_aside_categories").hide();
});
$(".btn_products_aside_brands").on("click", function () {
    $(".products_aside_brands").css("overflow", "auto");
    $(".btn_products_aside_brands").hide();
});
function updateWishlistModuleCounts(moduleCounts) {
    if (!moduleCounts) {
        return;
    }

    let activeModuleCount = null;

    $("[data-module-tab-count]").each(function () {
        let moduleCount = moduleCounts[$(this).data("module-tab-count")] || 0;
        $(this).text(moduleCount);

        if ($(this).closest("a").hasClass("active")) {
            activeModuleCount = moduleCount;
        }
    });

    if (activeModuleCount !== null) {
        $("[data-wishlist-total]").text(activeModuleCount);
    }
}

function removeWishlist() {
    $(".remove-wishlist-form").on("submit", function (event) {
        event.preventDefault();
        $.ajaxSetup({
            headers: {
                "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
            },
        });
        $.ajax({
            url: $(this).attr("action"),
            method: "POST",
            data: $(this).serialize(),
            beforeSend: function () {
                $("#loading").addClass("d-grid");
            },
            success: function (response) {
                toastMagic.success(response.message);
                $(".wishlist_count_status").html(response.count);
                $("#set-wish-list").html(response.wishlist);
                updateWishlistModuleCounts(response.module_counts);
                removeWishlist();
                $(".tooltip").html("");
            },
            complete: function () {
                $("#loading").removeClass("d-grid");
            },
        });
    });
}
removeWishlist();
$(".order-again").on("click", function () {
    let orderId = $(this).data("order-id");
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
        },
    });
    $.ajax({
        type: "POST",
        url: $("#order_again_url").data("action"),
        data: {
            order_id: orderId,
        },
        beforeSend: function () {
            $("#loading").addClass("d-grid");
        },
        success: function (response) {
            if (response.status === 1) {
                updateNavCart();
                if (response.errors && response.errors.length > 0) {
                    response.errors.forEach(function(error) {
                        toastMagic.warning(error);
                    });
                }
                toastMagic.success(response.message);
                try {
                    $("#quickViewModal").modal("hide");
                } catch (e) {

                }
                $(".order-again").attr('disabled', true);
                location.href = response.redirect_url;
                return false;
            } else if (response.status === 0) {
                toastMagic.warning(response.message);
                return false;
            }
        },
        complete: function () {
            $("#loading").removeClass("d-grid");
        },
    });
});

$(window).on("pageshow", function () {
    $(".order-again").removeAttr("disabled");
});

function shopFollowAction(shop_id) {
    const followButton = $(".follow_button");
    let status = followButton.data("status");
    if (parseInt(status) === 1) {
        Swal.fire({
            title: followButton.data("titletext"),
            showCancelButton: true,
            confirmButtonColor: "#1455AC",
            cancelButtonColor: "#d33",
            confirmButtonText: followButton.data("titletext2"),
            cancelButtonText: followButton.data("cancelbuttontext"),
        }).then((result) => {
            if (result.isConfirmed) {
                shopFollow(shop_id);
            }
        });
    } else {
        shopFollow(shop_id);
    }
}
function shopFollow(shop_id) {
    let followButton = $(".follow_button");
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
        },
    });
    $.ajax({
        url: $("#shop-follow-url").data("url"),
        method: "POST",
        data: {
            shop_id: shop_id,
        },
        beforeSend: function () {
            $("#loading").addClass("d-grid");
        },
        success: function (data) {
            if (data.value === 1) {
                toastMagic.success(data.message);
                $(".follower_count").html(data.followers);
                followButton.html(data.text);
                followButton.data("status", "1");
            } else if (data.value === 2) {
                toastMagic.success(data.message);
                $(".follower_count").html(data.followers);
                followButton.html(data.text);
                followButton.data("status", "0");
            } else {
                toastMagic.error(data.message);
                $("#loginModal").modal("show");
            }
        },
        complete: function () {
            $("#loading").removeClass("d-grid");
        },
    });
}

document.addEventListener('DOMContentLoaded', function () {
    const coupons = document.querySelectorAll('.coupon-copy');
    coupons.forEach(span => {
        span.addEventListener('click', function () {
            const code = this.getAttribute('data-copy-coupun');
            navigator.clipboard.writeText(code).then(() => {
                toastMagic.success(document.getElementById('successfully-coupon-copied').getAttribute('data-text'));
            }).catch(err => {
                console.error('Failed to copy: ', err);
            });
        });
    });
});

function getViewByOnclick() {
    $(".get-view-by-onclick").off("click.viewLink").on("click.viewLink", function () {
        location.href = $(this).data("link");
    });
}
getViewByOnclick();

function initTooltip() {
    let tooltipTriggerList = [].slice.call(
        document.querySelectorAll('[data-bs-toggle="tooltip"]')
    );
    tooltipTriggerList.map(function (tooltipTriggerEl) {
        return new bootstrap.Tooltip(tooltipTriggerEl, { trigger: 'hover' });
    });
    $(".minimum_Order_Amount_message").on("click", function () {
        let message = $(this).data("bs-title");
        toastMagic.warning(message);
    });
}

function checkPasswordMatch() {
    let password = $("#password").val();
    let confirmPassword = $("#confirm-password").val();
    let message = $("#message");
    let getText = $("#get-check-password-msg");
    message.removeAttr("style");
    message.html("");
    if (confirmPassword === "") {
        message.attr("style", "color:black");
        message.html(getText.data("retype"));
    } else if (password === "") {
        message.removeAttr("style");
        message.html("");
    } else if (password !== confirmPassword) {
        message.html(getText.data("not-match"));
        message.attr("style", "color:red");
    } else if (confirmPassword.length <= 7) {
        message.html(getText.data("character-limit"));
        message.attr("style", "color:red");
    } else {
        message.html(getText.data("match"));
        message.attr("style", "color:green");
    }
}
$("#confirm-password").on("keyup", function () {
    checkPasswordMatch();
});
$("#password").on("keyup", function () {
    if ($("#confirm-password").val() !== "") {
        checkPasswordMatch();
    }
});
$(".cancel-message").on("click", function () {
    toastMagic.info($("#get-cancel-message").data("text"));
});
$(".click-to-copy-code").on("click", function () {
    let copyCode = $(this).data("copy-code");
    let copiedMessage = $(this).data("copy-message") || $("#successfully-copied").data("text");
    navigator.clipboard
        .writeText(copyCode)
        .then(function () {
            toastMagic.success(copiedMessage);
        })
        .catch(function () {
            toastMagic.error($("#copied-failed").data("text"));
        });
});
$("#add-fund-to-wallet-form-btn").on("click", function () {
    if (!$("input[name='payment_method']:checked").val()) {
        toastMagic.error($("#get-select-payment-method-message").data("text"));
    }
});

$("#add-fund-amount-input").on("input change", function () {
    if ($(this).val() === "") {
        $("#add-fund-list-area").slideUp();
    } else {
        if (!isNaN($(this).val()) && $(this).val() < 0) {
            $(this).val(0);
            toastMagic.error($("#get-minus_value-message").data("text"));
        } else {
            $("#add-fund-list-area").slideDown();
        }
    }
});

$(".remove-mask-img").on("click", function () {
    $(".show-more--content").removeClass("active");
});

$(window).on("load", function () {
    getViewByOnclick();
});

$(".digital-product-download").on("click", function () {
    $.ajax({
        type: "GET",
        url: $(this).data("action"),
        responseType: "blob",
        beforeSend: function () {
            $("#loading").addClass("d-grid");
        },
        success: function (data) {
            if (data.status === 1 && data.file_path) {
                downloadFileUsingFileUrl(data.file_path);
            } else if (data.status === 0) {
                toastMagic.error(data.message);
            }
        },
        error: function () {},
        complete: function () {
            $("#loading").removeClass("d-grid");
        },
    });
});

function renderCustomImagePopup() {
    $(".custom-image-popup-init").each(function () {
        $(".custom-image-popup").magnificPopup({
            type: "image",
            closeOnContentClick: false,
            closeBtnInside: false,
            mainClass: "mfp-with-zoom mfp-img-mobile",
            image: {
                verticalFit: true,
                titleSrc: function (item) {
                    return (
                        item.el.attr("title") +
                        ' &middot; <a class="image-source-link" href="' +
                        item.el.attr("data-source") +
                        '" target="_blank">image source</a>'
                    );
                },
            },
            gallery: {
                enabled: true,
            },
            zoom: {
                enabled: true,
                duration: 300,
                opener: function (element) {
                    return element.find("img");
                },
            },
        });
    });
}
renderCustomImagePopup();

$(document).on("input", "#promo-code", function () {
    $("#coupon-code-apply").prop("disabled", $(this).val().trim() === "");
});

function renderCouponCodeApply() {
    $("#coupon-code-apply").on("click", function (e) {
        e.preventDefault();
        if ($("#promo-code").val().trim() === "") {
            return;
        }
        let submitCouponCode = $("#submit-coupon-code");
        $.ajaxSetup({
            headers: {
                "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
            },
        });
        $.ajax({
            type: submitCouponCode.attr("method"),
            url: submitCouponCode.attr("action"),
            data: submitCouponCode.serializeArray(),
            success: function (data) {
                if (parseInt(data.status) === 1) {
                    toastMagic.success(data.messages);
                } else {
                    toastMagic.error(data.messages);
                }
                setTimeout(function () {
                    location.reload();
                }, 2000);
            },
        });
    });
}
renderCouponCodeApply();

$(".close-element-onclick-by-data").on("click", function () {
    $($(this).data("selector")).slideUp("slow").fadeOut("slow");
});

function playAudio() {
    document.getElementById("myAudio").play();
}

$("#search-value").on("keyup", function () {
    let value = $(this).val().toLowerCase().trim();

    if (value === "") {
        $(".chat-list-item").show();
        $("#no-result").remove();
        return;
    }

    let hasResult = false;

    $(".chat-list-item").each(function () {
        let name = $(this).find("h6").text().toLowerCase().trim();

        if (name.indexOf(value) > -1) {
            $(this).show();
            hasResult = true;
        } else {
            $(this).hide();
        }
    });

    if (!hasResult) {
        if ($("#no-result").length === 0) {
            $(".chat-list.chatting-scrollbar").append(
                `<div id="no-result" class="text-center text-muted py-3">${$('#no-result-content').data('text')}</div>`
            );
        }
    } else {
        $("#no-result").remove();
    }
});

$(".remove-img-row-by-key").on("click", function () {
    let reviewId = $(this).data("review-id");
    let getPhoto = $(this).data("photo");
    let key = $(this).data("key");

    $.ajaxSetup({
        headers: { "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content") },
    });
    $.ajax({
        type: "POST",
        url: $(this).data("route"),
        data: {
            _method: "DELETE",
            id: reviewId,
            name: getPhoto,
        },
        success: function (response) {
            if (response.message) {
                toastMagic.success(response.message);
            }
            $(".img-container-" + key).remove();
        },
    });
});

function downloadFileUsingFileUrl(url) {
    fetch(url)
        .then((response) => response.blob().then((blob) => ({ blob, filename: downloadFileNameFromResponse(response, url) })))
        .then(({ blob, filename }) => {
            const blobUrl = window.URL.createObjectURL(new Blob([blob]));
            const link = document.createElement("a");
            link.href = blobUrl;
            link.setAttribute("download", filename);
            document.body.appendChild(link);
            link.click();
            link.parentNode.removeChild(link);
        })
        .catch((error) => console.error("Error downloading file:", error));
}

function downloadFileNameFromResponse(response, url) {
    const disposition = response.headers.get("Content-Disposition") || "";
    const encodedName = disposition.match(/filename\*\s*=\s*(?:UTF-8'')?([^;]+)/i);
    if (encodedName) {
        return decodeURIComponent(encodedName[1].trim().replace(/^"|"$/g, ""));
    }
    const plainName = disposition.match(/filename\s*=\s*"?([^";]+)"?/i);
    if (plainName) {
        return plainName[1].trim();
    }
    return decodeURIComponent(url.split("?")[0].split("/").pop());
}

$(".getDownloadFileUsingFileUrl").on("click", function () {
    let getLink = $(this).data("file-path");
    downloadFileUsingFileUrl(getLink);
});

function getSessionRecaptchaCode(sessionKey, inputSelector) {
    try {
        let routeGetSessionRecaptchaCode = $(
            "#route-get-session-recaptcha-code"
        );
        if (routeGetSessionRecaptchaCode.data("mode").toString() === "dev") {
            let string = ".";
            let intervalId = setInterval(() => {
                if (string === "......") {
                    string = ".";
                }
                string = string + ".";
                $(inputSelector).val(string);
            }, 100);

            setTimeout(() => {
                clearInterval(intervalId);
                $.ajaxSetup({
                    headers: {
                        "X-CSRF-TOKEN": $('meta[name="_token"]').attr(
                            "content"
                        ),
                    },
                });
                $.ajax({
                    type: "POST",
                    url: $("#route-get-session-recaptcha-code").data("route"),
                    data: {
                        sessionKey: sessionKey,
                    },
                    success: function (response) {
                        $(inputSelector).val(response?.code);
                    },
                });
            }, 1000);
        }
    } catch (e) {
        console.log(e);
    }
}

$(".get-session-recaptcha-auto-fill").each(function () {
    getSessionRecaptchaCode($(this).data("session"), $(this).data("input"));
});

$(".get-session-recaptcha-auto-fill").on("click", function () {
    getSessionRecaptchaCode($(this).data("session"), $(this).data("input"));
});

$('.otp-login-btn').on('click', function () {
    $(this).addClass('d-none');
    $('.manual-login-btn').removeClass('d-none');
    $('.manual-login-items').addClass('d-none');
    $('.otp-login-items').removeClass('d-none');
    $('.phone-input-with-country-picker-login').attr('required', true);
    $('.auth-email-input').attr('required', false);
    $('.auth-password-input').attr('required', false);
    $('.auth-login-type-input').val('otp-login');
})

$('.manual-login-btn').on('click', function () {
    $(this).addClass('d-none');
    $('.otp-login-btn').removeClass('d-none');
    $('.otp-login-items').addClass('d-none');
    $('.manual-login-items').removeClass('d-none');
    $('.phone-input-with-country-picker-login').attr('required', false);
    $('.auth-email-input').attr('required', true);
    $('.auth-password-input').attr('required', true);
    $('.auth-login-type-input').val('manual-login');
})

$('.customer-centralize-login-form').on('submit', async function (event) {
    event.preventDefault();

    var recaptchaContainer = document.getElementById('recaptcha_element_customer_login');
    if (recaptchaContainer && recaptchaContainer.innerHTML.trim()?.toString() !== "") {
        var response = grecaptcha.getResponse($('#recaptcha_element_customer_login').attr('data-login-id'));
        if (response.length === 0) {
            toastMagic.error($("#message-please-check-recaptcha").data("text"));
            return false;
        }
    }

    $.ajax({
        url: $(this).attr('action'),
        method: $(this).attr('method'),
        data: $(this).serialize(),
        beforeSend: function () {
            $("#loading").addClass("d-grid");
        },
        success: function (response) {
            responseManager(response)
        },
        error: function (xhr) {
            loginFailureResponseManager(xhr);
        },
        complete: function () {
            $("#loading").removeClass("d-grid");
            const widgetId = $('#recaptcha_element_customer_login').attr('data-login-id');
            if (widgetId) {
                grecaptcha.reset(widgetId);
            }
        },
    });
});

function loginFailureResponseManager(xhr) {
    if (xhr.status === 429) {
        toastMagic.error($("#message-too-many-login-attempts").data("text") || xhr.responseJSON?.message);
        return;
    }
    responseManager(xhr.responseJSON || {});
}

function responseManager(response) {
    if (response.status === 'success') {
        if (response.message) {
            toastMagic.success(response.message);
        }
        if (response?.redirectRoute) {
            location.href = response.redirectRoute;
        } else if (response?.redirect_url) {
            location.href = response?.redirect_url;
        }
    } else if (response.status === 'error') {
        if (response.message) {
            toastMagic.error(response.message);
        }
    } else if (response.status === 'warning') {
        if (response.message) {
            toastMagic.warning(response.message);
        }
    }

    if (response.errors) {
        for (
            let index = 0;
            index < response.errors.length;
            index++
        ) {
            toastMagic.error(response.errors[index].message);
        }
    } else if (response.error) {
        toastMagic.error(response.error);
    }

    if (response?.reload) {
        location.reload();
    }
}

$('.clean-phone-input-value').on("input", function () {
    $(this).val($(this).val().replace(/\s/g, ""));
});

$(".submitVerifyForm").on('click', function () {
    let formElement = $(this).closest('form');
    formElement.attr('action', formElement.data('verify'));
    $(this).closest('form').submit();
});

$(".resendVerifyForm").on('click', function () {
    let formElement = $(this).closest('form');
    formElement.attr('action', formElement.data('resend'));
    $(this).closest('form').submit();
});

$(document).ready(function () {
    $('.form-check-inner input[type="checkbox"]').each(function () {
        $(this).on("change", function () {
            const isChecked = $(this).prop("checked");
            const $subgroup = $(this)
                .closest(".form-check-inner")
                .siblings(".form-check-subgroup");
            if (!$(this).prop("checked")) {
                $subgroup.find('input[type="checkbox"]').prop("checked", false);
            }
            if (isChecked) {
                $subgroup.slideDown(200);
            } else {
                $subgroup.slideUp(200);
            }
        });
        $(this).trigger("change");
    });
});

function actionRequestForProductRestockFunctionality() {
    $(".product-restock-request-button").on("click", function () {
        let isLoggedIn = $(this).data('auth')?.toString();
        if (isLoggedIn === 'true' || isLoggedIn === '1') {
            let parentElement = $(this).closest('.product-cart-option-container');
            let productCartForm = parentElement.find('.addToCartDynamicForm');
            let getFrom = $(this).data('form')?.toString();
            if (productCartForm?.length <= 0 && getFrom && getFrom !== '') {
                productCartForm = $(getFrom);
            }
            getRequestForProductRestock(productCartForm);
        } else {
            toastMagic.warning($(".login-warning").data("login-warning-message"));
            $("#quickViewModal").modal("hide");
            $("#loginModal").modal("show");
        }
    });
}

actionRequestForProductRestockFunctionality();

function getRequestForProductRestock(formElement) {
    let button = $(".product-restock-request-button");
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
        },
    });
    $.ajax({
        url: $("#route-product-restock-request").data("url"),
        type: "POST",
        data: formElement.serializeArray(),
        beforeSend: function () {
            $("#loading").addClass("d-grid");
        },
        success: function (response) {
            responseManager(response)
            button.attr('disabled', true);
            button.text(button.data('requested'));
            try {
                subscribeToNotificationTopics([response?.fcm_topic]);
            } catch (e) {
                console.log(e)
            }
        },
        complete: function () {
            $("#loading").removeClass("d-grid");
        },
    });
}

function productRestockStockLimitStatus(response) {
    let mainElement = $('.product-restock-stock-alert');
    mainElement.find('.title').html(response?.title);
    mainElement.find('.image').attr("width", 50).attr('src', response?.image);
    mainElement.find('.message').html(response?.body);
    mainElement.find('.product-link').attr('data-link', response?.route);
    mainElement.addClass("active");
    setTimeout(() => {
        mainElement.removeClass("active");
    }, 100000)
}

$(".product-restock-stock-close").on("click", function () {
    $(".product-restock-stock-alert").removeClass("active");
});

$(".call-route-alert").on("click", function () {
    let route = $(this).data("route");
    let message = $(this).data("message");
    route_alert(route, message, $(this).data("method"));
});
function submitPostForm(url) {
    let target = new URL(url, window.location.href);
    let form = document.createElement("form");
    form.method = "POST";
    form.action = target.origin + target.pathname;
    let fields = { _token: $('meta[name="_token"]').attr("content") };
    target.searchParams.forEach(function (value, key) {
        fields[key] = value;
    });
    Object.keys(fields).forEach(function (name) {
        let input = document.createElement("input");
        input.type = "hidden";
        input.name = name;
        input.value = fields[name];
        form.appendChild(input);
    });
    document.body.appendChild(form);
    form.submit();
}


$(".product-details-sticky-collapse-btn").on("click", function () {
    $(this).toggleClass('rotate-180');
    $('.product-details-sticky-top').slideToggle('slow');
})

$('.only-integer-input-field').on("keypress keyup change", function (event) {
    let inputValue = $(this).val();
    if (event.type === "keypress" && (event.which < 48 || event.which > 57) && event.which !== 46) {
        event.preventDefault();
    }
    if ((inputValue.match(/\./g) || []).length > 1) {
        $(this).val(inputValue.slice(0, inputValue.lastIndexOf('.')));
    }
    $(this).val(inputValue.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1'));
});

function updateBrowserURL(baseUrl, queryParams) {
    const queryParamsFilter = queryParams.filter(item => item.name !== '_token')
        .map(item => `${encodeURIComponent(item.name)}=${encodeURIComponent(item.value)}`)
        .join('&');
    const newUrl = baseUrl + '?' + queryParamsFilter;
    history.pushState(null, null, newUrl);
}

$('.form-loading-button-form').on('submit', function () {
    $(this).find('[type="submit"]').addClass('active-loading').attr('disabled', true);
    $(this).find('.form-cancel-button').attr('disabled', true);
});

$(".get-seller-regi-recaptcha-verify-aster").on("click", function () {
    let url = $(this).data("link");
    let genUrl = url.replace(":dummy-id", Math.random());
    sellerRegiRecaptchaAster(genUrl);
});

function sellerRegiRecaptchaAster(url) {
    url = url + "?captcha_session_id=vendorRecaptchaSessionKey";
    console.log(url);
    let inputElement = $('#default_recaptcha_seller_id');
    if (inputElement?.length > 0) {
        inputElement.attr('src', url);
    }
}

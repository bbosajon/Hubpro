"use strict";

(function ($) {
    $(".profile-aside-btn").on("click", function () {
        $("#shop-sidebar, .profile-aside-overlay").toggleClass("active");
    });
    $(".profile-aside-close-btn, .profile-aside-overlay").on(
        "click",
        function () {
            $("#shop-sidebar, .profile-aside-overlay").removeClass("active");
        }
    );

    $(".stopPropagation").on("click", function (e) {
        e.stopPropagation();
    });

    try {
        $('[data-toggle="tooltip"]').tooltip();
    } catch (e) {
    }
})(jQuery);

$(document).ready(function () {
    const stickyElement = $(".bottom-sticky_ele");
    const offsetElement = $(".bottom-sticky_offset");

    if (stickyElement.length !== 0) {
        $(window).on("scroll", function () {
            const elementOffset =
                offsetElement.offset().top - $(window).height() / 1.2;
            const scrollTop = $(window).scrollTop();

            if (scrollTop >= elementOffset) {
                stickyElement.addClass("stick");
            } else {
                stickyElement.removeClass("stick");
            }
        });
    }

    getReferralCodeFromURL();

    var svgInlineCache = {};

    function applyInlineSvg($img, data) {
        var imgID = $img.attr("id");
        var imgClass = $img.attr("class");
        var $svg = jQuery(data).find("svg").clone();

        if (typeof imgID !== "undefined") {
            $svg = $svg.attr("id", imgID);
        }
        if (typeof imgClass !== "undefined") {
            $svg = $svg.attr("class", imgClass + " replaced-svg");
        }

        $svg = $svg.removeAttr("xmlns:a");

        if (!$svg.attr("viewBox") && $svg.attr("height") && $svg.attr("width")) {
            $svg.attr("viewBox", "0 0 " + $svg.attr("height") + " " + $svg.attr("width"));
        }

        $img.replaceWith($svg);
    }

    window.inlineSvgImages = function (scope) {
        $(scope).find("img.svg").each(function () {
            var $img = jQuery(this);
            var imgURL = $img.attr("src");
            if (!imgURL) {
                return;
            }

            var cached = svgInlineCache[imgURL];
            if (cached) {
                if (cached.data) {
                    applyInlineSvg($img, cached.data);
                } else {
                    cached.pending.push($img);
                }
                return;
            }

            svgInlineCache[imgURL] = cached = { data: null, pending: [$img] };
            jQuery.get(
                imgURL,
                function (data) {
                    cached.data = data;
                    var queued = cached.pending;
                    cached.pending = [];
                    jQuery.each(queued, function (index, $queuedImg) {
                        applyInlineSvg($queuedImg, data);
                    });
                },
                "xml"
            );
        });
    };

    window.inlineSvgImages(document);
});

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

if (typeof window.beginLocalePreferenceSwitch !== "function") {
    let isLocalePreferenceSwitching = false;

    window.beginLocalePreferenceSwitch = function ($trigger) {
        if (isLocalePreferenceSwitching) {
            return false;
        }

        isLocalePreferenceSwitching = true;
        $trigger.addClass("is-switching").closest(".hm-panel, .sh-account").addClass("is-switching");

        return true;
    };
}

if (!$(document).data("currency-switch-bound")) {
    $(document).data("currency-switch-bound", true);

    $(".get-currency-change-function").on("click", function () {
        if (!window.beginLocalePreferenceSwitch($(this))) {
            return;
        }

        currencyChangeFunction($(this).data("code"));
    });
}

function currencyChangeFunction(currency_code) {
    $.ajaxSetup({
        headers: { "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content") },
    });
    $.ajax({
        type: "POST",
        url: $("#route-currency-change").data("url"),
        data: { currency_code: currency_code },
        success: function (data) {
            queueLocaleSwitchToast(data.message);
            location.reload();
        },
    });
}

if (!$(document).data("language-switch-bound")) {
    $(document).data("language-switch-bound", true);

    $(".change-language").on("click", function () {
        if (!window.beginLocalePreferenceSwitch($(this))) {
            return;
        }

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
            success: function (data) {
                queueLocaleSwitchToast(data.message);
                location.reload();
            },
            error: function () {
                location.reload();
            },
        });
    });
}

function getReferralCodeFromURL() {
    let getAuthStatus = $("#is-customer-auth-active").data("value");
    if (getAuthStatus == 0) {
        const currentUrl = new URL(window.location.href);
        const referralCodeParameter = new URLSearchParams(
            currentUrl.search
        ).get("referral_code");
        if (referralCodeParameter) {
            let referralCodeInput = $("#referral_code");
            if ($("#is-request-customer-auth-sign-up").data("value")) {
                if (referralCodeInput.length) {
                    referralCodeInput.val(referralCodeParameter);
                }
            } else {
                let redirectLink = $("#route-customer-auth-sign-up").data(
                    "url"
                );
                window.location.href =
                    redirectLink +
                    "?referral_code=" +
                    referralCodeParameter;
            }
        }
    }
}

$(".category-menu-toggle-btn").on("click", function () {
    $(".dropdown-menu.show").removeClass("show").parent().removeClass("show")
        .children(".dropdown-toggle").attr("aria-expanded", "false");
    $(".megamenu-wrap").toggleClass("show");
});

$(document).on("show.bs.dropdown", function () {
    $(".megamenu-wrap").removeClass("show");
});

$(document).on("click", function (event) {
    if (!$(event.target).closest(".category-menu-toggle-btn, .megamenu-wrap").length) {
        $(".megamenu-wrap").removeClass("show");
    }
});

$(".navbar-tool-icon-box").on("click", function () {
    $(".megamenu-wrap").removeClass("show");
});

$(window).on("scroll", function () {
    $(".megamenu-wrap").removeClass("show");
});

$(".close-search-form-mobile").on("click", function () {
    $(".search-form-mobile").removeClass("active");
});
$(".open-search-form-mobile").on("click", function () {
    $(".search-form-mobile").addClass("active");
});

$(".get-view-by-onclick").on("click", function () {
    location.href = $(this).data("link");
});

$(".get-login-recaptcha-verify").on("click", function () {
    let url = $(this).data("link");
    customerLoginRecaptcha(url);
});
$(".get-login-verify-recaptcha-verify").on("click", function () {
    let url = $(this).data("link");
    customerLoginVerifyRecaptcha(url);
});

function customerLoginVerifyRecaptcha(url) {
    url =
        url +
        "/" +
        Math.random() +
        "?captcha_session_id=default_recaptcha_id_customer_login_verify";
    document.getElementById("customer_login_verify_recaptcha_id").src = url;
}
function customerLoginRecaptcha(url) {
    url =
        url +
        "/" +
        Math.random() +
        "?captcha_session_id=default_recaptcha_id_customer_login";
    document.getElementById("customer_login_recaptcha_id").src = url;
}

$(".get-regi-recaptcha-verify").on("click", function () {
    let url = $(this).data("link");
    customerRegiRecaptcha(url);
});
$(".get-seller-regi-recaptcha-verify").on("click", function () {
    let url = $(this).data("link");
    let genUrl = url.replace(":dummy-id", Math.random());
    sellerRegiRecaptcha(genUrl);
});
function sellerRegiRecaptcha(url) {
    url = url + "?captcha_session_id=vendorRecaptchaSessionKey";
    let inputElement = $('#default_recaptcha_id');
    if (inputElement?.length > 0) {
        inputElement.attr('src', url);
    }
}
function customerRegiRecaptcha(url) {
    url =
        url +
        "/" +
        Math.random() +
        "?captcha_session_id=default_recaptcha_id_customer_regi";
    document.getElementById("default_recaptcha_id").src = url;
}

$(".get-vendor-regi-recaptcha-verify").on("click", function () {
    let genUrl = $(this).data("link");
    genUrl = genUrl.replace(":dummy-id", Math.random());
    vendorRegiRecaptcha(genUrl);
});

function vendorRegiRecaptcha(url) {
    let genUrl = url + "?captcha_session_id=default_recaptcha_id_seller_registration";
    document.getElementById("default_recaptcha_id").src = genUrl;

}

$("#inputChecked").change(function () {
    if ($(this).is(":checked")) {
        $("#sign-up").removeAttr("disabled");
    } else {
        $("#sign-up").attr("disabled", "disabled");
    }
});

$(".submitVerifyForm").on("click", function () {
    let formElement = $(this).closest("form");
    formElement.attr("action", formElement.data("verify"));
    $(this).closest("form").submit();
});

$(".resendVerifyForm").on("click", function () {
    let formElement = $(this).closest("form");
    formElement.attr("action", formElement.data("resend"));
    $(this).closest("form").submit();
});

$("#customerOtpVerify").click(function () {
    $("input.otp-field").val("");
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
        },
    });
    $.ajax({
        url: $(this).data("url"),
        method: "POST",
        dataType: "json",
        data: {
            identity: $(this).data("identity"),
        },
        beforeSend: function () {
            $("#loading").addClass("d-grid");
        },
        success: function (data) {
            if (data.status == 1) {
                let newCounter = $(".verifyCounter");
                let newSeconds = data.new_time;

                function new_tick() {
                    let minutes = Math.floor(newSeconds / 60);
                    let seconds = newSeconds % 60;
                    newSeconds--;
                    newCounter.html(
                        minutes +
                        ":" +
                        (seconds < 10 ? "0" : "") +
                        String(seconds)
                    );
                    if (newSeconds > 0) {
                        setTimeout(new_tick, 1000);
                        $(".resend-otp-button").attr("disabled", true);
                        $(".resend_otp_custom").slideDown();
                    } else {
                        $(".resend-otp-button").removeAttr("disabled");
                        newCounter.html("0:00");
                        $(".resend_otp_custom").slideUp();
                    }
                }

                new_tick();
                toastMagic.success(data.message);
            } else {
                toastMagic.error(data.message);
            }
        },
        complete: function () {
            $("#loading").removeClass("d-grid");
        },
    });
});

$(".get-contact-recaptcha-verify").on("click", function () {
    let url = $(this).data("link");
    url = url + "/" + Math.random();
    document.getElementById("default_recaptcha_id").src = url;
});

$(".check-password-match").on("change", function () {
    checkPasswordMatch();
});

function checkPasswordMatch() {
    let password = $("#password").val();
    let confirmPassword = $("#confirm_password").val();
    let messageElement = $("#message");
    messageElement.removeAttr("style");
    messageElement.html("");
    if (confirmPassword === "") {
        messageElement.attr("style", "color:black");
        messageElement.html($("#message-please-retype-password").data("text"));
    } else if (password === "") {
        messageElement.removeAttr("style");
        messageElement.html("");
    } else if (password !== confirmPassword) {
        messageElement.html($("#message-password-not-match").data("text"));
        messageElement.attr("style", "color:red");
    } else if (confirmPassword.length <= 6) {
        messageElement.html($("#message-password-need-longest").data("text"));
        messageElement.attr("style", "color:red");
    } else {
        messageElement.html($("#message-password-match").data("text"));
        messageElement.attr("style", "color:green");
    }
}

$(document).ready(function () {
    $("#confirm_password").keyup(checkPasswordMatch);
});

function accountImageReadURL(input) {
    if (input.files && input.files[0]) {
        let maxFileSizeLimit = Number(input?.dataset?.maxSize || ($('#imageUploadMaxSize').data('max-size') || 20)) * 1024 * 1024;
        if (!(maxFileSizeLimit && maxFileSizeLimit < input.files[0]?.size)) {
            setTimeout(function () {
                var reader = new FileReader();
                reader.onload = function (e) {
                    $("#blah").attr("src", e.target.result);
                };
                reader.readAsDataURL(input.files[0]);
            }, 1000)
        }
    }
}

$("#files").change(function () {
    accountImageReadURL(this);
});

$(".update-account-info").on("click", function () {
    $("#profile_form").submit();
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


$(".filter-ico-button").on("click", function () {
    $(".__shop-page-sidebar").toggleClass("active");
});

$(".shop-page-sidebar-close").on("click", function () {
    $(".__shop-page-sidebar").removeClass("active");
});

$(".action-sort-shop-products-by-data").on("change", function () {
    sortShopProductsByData($(this).val());
});

$("#shop-view-chat-form").on("submit", function (e) {
    e.preventDefault();
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
        },
    });
    $.ajax({
        type: "post",
        url: $("#route-messages-store").data("url"),
        data: $("#shop-view-chat-form").serialize(),
        success: function (response) {
            toastMagic.success($("#message-send-successfully").data("text"));
            $("#shop-view-chat-form").trigger("reset");
        },
    });
});

$(".menu--caret").on("click", function (e) {
    var element = $(this).closest(".menu--caret-accordion");
    if (element.hasClass("open")) {
        element.removeClass("open");
        element.find(".menu--caret-accordion").removeClass("open");
        element.find(".card-body").slideUp(300, "swing");
    } else {
        element.addClass("open");
        element.children(".card-body").slideDown(300, "swing");
        element
            .siblings(".menu--caret-accordion")
            .children(".card-body")
            .slideUp(300, "swing");
        element.siblings(".menu--caret-accordion").removeClass("open");
        element
            .siblings(".menu--caret-accordion")
            .find(".menu--caret-accordion")
            .removeClass("open");
        element
            .siblings(".menu--caret-accordion")
            .find(".card-body")
            .slideUp(300, "swing");
    }
});

$("#seller-chat-form").on("submit", function (e) {
    e.preventDefault();
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
        },
    });
    $.ajax({
        type: "post",
        url: $("#route-messages-store").data("url"),
        data: $(this).serialize(),
        success: function (response) {
            toastMagic.success($("#message-send-successfully").data("text"));
            $("#seller-chat-form").trigger("reset");
        },
    });
});

$("#deliveryman-chat-form").on("submit", function (e) {
    e.preventDefault();
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
        },
    });
    $.ajax({
        type: "post",
        url: $("#route-messages-store").data("url"),
        data: $(this).serialize(),
        success: function (response) {
            toastMagic.success($("#message-send-successfully").data("text"));
            $("#deliveryman-chat-form").trigger("reset");
        },
    });
});

$(".rating-label-wrap input[type=range]").on("change", function () {
    let ratingVal = $(this).val();
    let ratingContent = $(".rating_content_delivery_man");
    let rattingTextAreaClass = $(".text-area-class");
    let rattingMessages = $("#message-ratingContent");
    let htmlDir = $("#system-session-direction").data("value");
    let position = "left";
    if (htmlDir === "rtl") {
        position = "right";
    }
    switch (ratingVal) {
        case "1":
            ratingContent
                .text(rattingMessages.data("poor"))
                .css(position, "5px");
            rattingTextAreaClass.attr("placeholder", "");
            break;
        case "2":
            ratingContent
                .text(rattingMessages.data("average"))
                .css(position, "36px");
            rattingTextAreaClass.attr("placeholder", "");
            break;
        case "3":
            ratingContent
                .text(rattingMessages.data("good"))
                .css(position, "85px");
            rattingTextAreaClass.attr(
                "placeholder",
                rattingMessages.data("good-message")
            );
            break;
        case "4":
            ratingContent
                .text(rattingMessages.data("good2"))
                .css(position, "112px");
            rattingTextAreaClass.attr(
                "placeholder",
                rattingMessages.data("good2-message")
            );
            break;
        case "5":
            ratingContent
                .text(rattingMessages.data("excellent"))
                .css(position, "155px");
            rattingTextAreaClass.attr(
                "placeholder",
                rattingMessages.data("excellent-message")
            );
            break;
        default:
            break;
    }
});

$("#add_fund_to_wallet_form_btn").on("click", function () {
    if (!$("input[name='payment_method']:checked").val()) {
        toastMagic.error($("#message-select-payment-method").data("text"));
    }
});

$("#add-fund-amount-input").on("input change", function () {
    if (!isNaN($(this).val()) && $(this).val() < 0) {
        $(this).val(0);
        toastMagic.error($("#message-cannot-input-minus-value").data("text"));
    }
});

$(".click-to-copy-coupon").on("click", function () {
    let copiedText = $(this).data("value");
    navigator.clipboard
        .writeText(copiedText)
        .then(function () {
            toastMagic.success($("#message-coupon-copied").data("text"));
        })
        .catch(function (error) {
            toastMagic.error($("#message-copied-failed").data("text"));
        });
});
$(".click-to-copy-data-value").on("click", function () {
    let copiedText = $(this).data("value");
    let tempTextarea = $("<textarea>");
    $("body").append(tempTextarea);
    tempTextarea.val(copiedText).select();
    document.execCommand("copy");
    tempTextarea.remove();
    toastMagic.success($("#message-successfully-copied").data("text"));
});

function showAjaxResponseErrors(xhr) {
    let payload = xhr?.responseJSON;

    if (Array.isArray(payload?.errors)) {
        payload.errors.forEach(function (item) {
            toastMagic.error(item.message ?? item);
        });
        return;
    }

    if (payload?.error) {
        toastMagic.error(payload.error);
        return;
    }

    if (payload?.message) {
        toastMagic.error(payload.message);
        return;
    }

    toastMagic.error($("#text-validate-translate").data("something-went-wrong"));
}

$("#customer-register-form").on("submit", function (e) {
    e.preventDefault();
    $.ajax({
        type: "POST",
        url: $(this).attr("action"),
        data: $(this).serialize(),
        beforeSend: function () {
            $("#loading").addClass("d-grid");
        },
        success: function (response) {
            if (response.errors) {
                for (let index = 0; index < response.errors.length; index++) {
                    toastMagic.error(response.errors[index].message);
                }
            } else if (response.error) {
                toastMagic.error(response.error);
            } else if (response.status === 1) {
                toastMagic.success(response.message);
            }

            if (response?.redirect_url) {
                window.location.href = response.redirect_url;
            }
        },
        error: function (xhr) {
            showAjaxResponseErrors(xhr);
        },
        complete: function () {
            $("#loading").removeClass("d-grid");
        },
    });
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
            $(".img_row" + key).remove();
        },
    });
});

$(".customer-account-delete-by-route").on("click", function () {
    $("#shop-sidebar").removeClass("active");
    $(".profile-aside-overlay ").removeClass("active");
    let route = $(this).data("route");
    let message = $(this).data("message");
    route_alert(route, message, $(this).data("method"));
});

$(".show-instant-image").on("click", function () {
    let link = $(this).data("link");
    showInstantImage(link);
});

function showInstantImage(link) {
    $("#attachment-view").attr("src", link);
    $("#show-modal-view").modal("toggle");
}

function couponCode() {
    $("#coupon-code-ajax .input_code").on("input", function () {
        $("#apply-coupon-code").prop("disabled", $.trim($(this).val()) === "");
    });

    $("#apply-coupon-code").on("click", function () {
        if ($.trim($("#coupon-code-ajax .input_code").val()) === "") {
            return;
        }
        $.ajaxSetup({
            headers: {
                "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
            },
        });
        $.ajax({
            type: "POST",
            url: $("#route-coupon-apply").data("url"),
            data: $("#coupon-code-ajax").serializeArray(),
            success: function (data) {
                let messages = data.messages;
                if (data.status) {
                    toastMagic.success(messages);
                } else {
                    toastMagic.error(messages);
                }
                setTimeout(function () {
                    location.reload();
                }, 2000);
            },
        });
    });
}

couponCode();

$(".password-toggle-btn").on("click", function () {
    let checkbox = $(this).find("input[type=checkbox]");
    let eyeIcon = $(this).find("i");
    checkbox.change(function () {
        if (checkbox.is(":checked")) {
            eyeIcon.removeClass("tio-hidden").addClass("tio-invisible");
        } else {
            eyeIcon.removeClass("tio-invisible").addClass("tio-hidden");
        }
    });
});

$(".filter-show-btn").on("click", function () {
    $("#shop-sidebar").toggleClass("show active");
});

$(".cz-sidebar-header .close").on("click", function () {
    $("#shop-sidebar").removeClass("show active");
});

$(".remove-address-by-modal").on("click", function () {
    let link = $(this).data("link");
    $("#remove-address-link").attr("href", link);
    $("#remove-address").modal("show");
});

var backgroundImage = $("[data-bg-img]");
backgroundImage
    .css("background-image", function () {
        return 'url("' + $(this).data("bg-img") + '")';
    })
    .removeAttr("data-bg-img")
    .addClass("bg-img");

$(".get-order-again-function").on("click", function () {
    let orderId = $(this).data("id");
    order_again(orderId);
});

function order_again(orderId) {
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
        },
    });
    $.ajax({
        type: "POST",
        url: $("#route-cart-order-again").data("url"),
        data: { order_id: orderId },
        beforeSend: function () {
            $("#loading").show();
        },
        success: function (response) {
            if (response.status === 1) {
                updateNavCart();
                toastMagic.success(response.message);
                location.href = response.redirect_url;
                return false;
            } else if (response.status === 0) {
                toastMagic.warning(response.message);
                return false;
            }
        },
        complete: function () {
            $("#loading").hide();
        },
    });
}

function setHeaderSearchLoading($input, isLoading) {
    const $form = $input.closest("form");

    if (!$form.length) {
        return;
    }

    const pending = Math.max(($form.data("search-pending") || 0) + (isLoading ? 1 : -1), 0);
    $form.data("search-pending", pending);
    $form.toggleClass("is-searching", pending > 0);
}

$(".search-bar-input-mobile").keyup(function () {
    let name = $(".search-bar-input-mobile").val();
    if (name.length > 0) {
        $.get({
            url: $("#route-searched-products").data("url"),
            dataType: "json",
            data: {
                name: name,
            },
            beforeSend: function () {
                setHeaderSearchLoading($(".search-bar-input-mobile"), true);
            },
            success: function (data) {
                $(".search-result-box").empty().html(data.result);
                $(".search-card").css("display", "block");
                $(".search-result-product").on("mouseover", function () {
                    $(".search-bar-input-mobile").val(
                        $(this).data("product-name")
                    );
                });
            },
            complete: function () {
                setHeaderSearchLoading($(".search-bar-input-mobile"), false);
            },
        });
    } else {
        $(".search-result-box").empty();
        $(".search-card").css("display", "none");
    }
});

$(".search-bar-input").keyup(function () {
    let searchBarInputElement = $(".search-bar-input");
    let name = searchBarInputElement.val();
    searchBarInputElement.data("given-value", name);
    if (name.length > 0) {
        $.get({
            url: $("#route-searched-products").data("url"),
            dataType: "json",
            data: {
                name: name,
            },
            beforeSend: function () {
                setHeaderSearchLoading(searchBarInputElement, true);
            },
            success: function (data) {
                if (searchBarInputElement.data("given-value") !== name) {
                    return;
                }

                const hasResult = $.trim(data.result || "").length > 0;
                $(".search-result-box").empty().html(hasResult ? data.result : "");
                $(".search-card").css("display", hasResult ? "block" : "none");
                $(".search-result-product").on("mouseover", function () {
                    searchBarInputElement.val($(this).data("product-name"));
                });
                $(".search-result-product").on("mouseleave", function () {
                    searchBarInputElement.val(
                        searchBarInputElement.data("given-value")
                    );
                });
            },
            complete: function () {
                setHeaderSearchLoading(searchBarInputElement, false);
            },
        });
    } else {
        $(".search-result-box").empty();
        $(".search-card").css("display", "none");
    }
});

$(".clickable").click(function () {
    window.location = $(this).find("a").attr("href");
    return false;
});

function addWishlist(product_id, modalId) {
    $.ajaxSetup({
        headers: { "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content") },
    });
    $.ajax({
        url: $("#route-store-wishlist").data("url"),
        method: "POST",
        data: { product_id: product_id },
        success: function (data) {
            if (data.value == 1) {
                $(".countWishlist").html(data.count);
                $(".countWishlist-" + product_id).text(data.product_count);
                $(".tooltip").html("");
                $(`.wishlist_icon_${product_id}`)
                    .removeClass("fa fa-heart-o")
                    .addClass("fa fa-heart");
                $(".wishlist-tooltip").find(".remove").hide();
                $(".wishlist-tooltip").find(".add").show();
                $(".wishlist-tooltip").show();
                const timer = setTimeout(() => {
                    $(".wishlist-tooltip").hide();
                }, 2000);
                $(`#${modalId}`).modal("show");
                return () => clearTimeout(timer);
            } else if (data.value == 2) {
                $(".wishlist-tooltip").find(".remove").show();
                $(".wishlist-tooltip").find(".add").hide();
                $(".wishlist-tooltip").show();
                const timer = setTimeout(() => {
                    $(".wishlist-tooltip").hide();
                }, 2000);
                $(".countWishlist").html(data.count);
                $(".countWishlist-" + product_id).text(data.product_count);
                $(`.wishlist_icon_${product_id}`)
                    .removeClass("fa fa-heart")
                    .addClass("fa fa-heart-o");
                return () => clearTimeout(timer);
            } else {
                $("#login-alert-modal").modal("show");
            }
        },
    });
}

$(".function-remove-wishList").on("click", function () {
    let productId = $(this).data("id");
    let modalId = $(this).data("modal");
    removeWishlist(productId, modalId);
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

function removeWishlist(productId, modalId) {
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
        },
    });
    $.ajax({
        url: $("#route-delete-wishlist").data("url").replace("__ID__", productId),
        method: "POST",
        data: { _method: "DELETE" },
        beforeSend: function () {
            $("#loading").show();
        },
        success: function (data) {
            $(`#${modalId}`).modal("show");
            let countWishlistElement = $(".countWishlist");
            let messageNoDataFound = $("#message-no-data-found").data("text");
            countWishlistElement.html(
                parseInt(countWishlistElement.html()) - 1
            );
            $("#row_id" + productId).hide();
            updateWishlistModuleCounts(data.module_counts);
            $(".tooltip").html("");
            if (parseInt(countWishlistElement.html()) % 15 === 0) {
                let wishlistPaginatedPage = $("#wishlist_paginated_page");
                if (wishlistPaginatedPage.val() == 1) {
                    $("#set-wish-list")
                        .empty()
                        .append(
                            `<h6 class="text-muted text-center">` +
                            messageNoDataFound +
                            `</h6>`
                        );
                } else {
                    let pageValue = wishlistPaginatedPage.val();
                    window.location.href =
                        $("#route-wishlists").data("url") +
                        "?page=" +
                        (pageValue - 1);
                }
            }
        },
        complete: function () {
            $("#loading").hide();
        },
    });
}

function renderQuickViewFunction() {
    $(".action-product-quick-view").off("click.quickView").on("click.quickView", function () {
        let productId = $(this).data("product-id");
        productQuickView(productId);
    });
}

$(window).on("load", function () {
    renderQuickViewFunction();
});

function productQuickView(product_id) {
    $.get({
        url: $("#route-quick-view").data("url"),
        dataType: "json",
        data: {
            product_id: product_id,
        },
        beforeSend: function () {
            $("#loading").show();
        },
        success: function (data) {
            $("#quick-view-modal").empty().html(data.view);
            renderOwlCarouselSilder();
            commonFunctionalityForProductView();
            $("#quick-view").modal("show");
        },
        complete: function () {
            $("#loading").hide();
        },
    });
}

$(".action-hide-billing-address").on("click", function () {
    hideBillingAddressFunction();
});

function hideBillingAddressFunction() {
    let checkSameAsShipping = $("#same_as_shipping_address").is(":checked");
    if (checkSameAsShipping) {
        $("#hide_billing_address").hide();
    } else {
        $("#hide_billing_address").show();
    }
}

$(".action-billing-address-hide").on("click", function () {
    billingAddressFunction();
});

function billingAddressFunction() {

    $("#bh-0").prop("checked", true);
    $("#billing_model").collapse();
}

function productQuickViewFunctionalityInitialize() {
    cartQuantityInitialize();

    getVariantPrice(".add-to-cart-details-form");

    $(".add-to-cart-details-form input").on("change", function () {
        getVariantPrice(".add-to-cart-details-form");
    });

    $(document).ready(function () {
        $('[data-toggle="tooltip"]').tooltip();
        $('[data-toggle="popover"]').popover();
    });

    $(".quick-view-preview-image-by-color").on("click", function () {
        let id = $("#preview-img" + $(this).data("key"));
        $(id).click();
    });
}

$(".product-details-sticky-collapse-btn").on("click", function () {
    $(this).toggleClass("rotate-180");
    $(".product-details-sticky-top").slideToggle("slow");
});

function hideProductDetailsStickySection() {
    $("html, body").animate({ scrollTop: 0 }, "slow");
    setTimeout(() => {
        $(".product-details-sticky-section").removeClass("active");
    });
}

function addToCart(
    formSelector = ".add-to-cart-details-form",
    redirect_to_checkout = false,
    url = null
) {
    if (checkValidityForVariantPrice(formSelector)) {
        $.ajaxSetup({
            headers: {
                "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
            },
        });

        let existCartItem = $('.product-exist-in-cart-list[name="key"]').val();
        let redirectToCheckoutValue = redirect_to_checkout.toString();

        let formActionUrl = $("#route-cart-add").data("url");
        if (existCartItem !== "" && !redirect_to_checkout) {
            formActionUrl = $("#route-cart-updateQuantity-guest").data("url");
        }

        $.post({
            url: formActionUrl,
            data: $(formSelector)
                .serializeArray()
                .concat({
                    name: "buy_now",
                    value: redirect_to_checkout ? 1 : 0,
                }),
            beforeSend: function () {
                $("#loading").show();
            },
            success: function (response) {
                if (response.status === 2) {
                    if (redirectToCheckoutValue !== "false") {
                        hideProductDetailsStickySection();
                        $("#buyNowModal-body").html(
                            response.shippingMethodHtmlView
                        );
                        $("#quick-view").modal("hide");
                        $("#buyNowModal").modal("show");
                        return false;
                    }
                }
                if (response.status == 1) {
                    updateNavCart();
                    toastMagic.success(response.message);

                    let actionAddToCartBtn = $(formSelector).find(".product-add-to-cart-button");
                    $(formSelector).find('.product-exist-in-cart-list[name="key"]').val(response.in_cart_key);
                    actionAddToCartBtn.html(actionAddToCartBtn.data("update"));

                    let topAddToCartBtn = $('.add-to-cart-details-form').find('.product-add-to-cart-button');
                    let bottomStickyAddToCart = $('.add-to-cart-sticky-form').find('.product-add-to-cart-button');
                    topAddToCartBtn.html(topAddToCartBtn.data("update"));
                    bottomStickyAddToCart.html(bottomStickyAddToCart.data("update"));

                    $('.add-to-cart-details-form').find('.product-exist-in-cart-list[name="key"]').val(response.in_cart_key);
                    $('.add-to-cart-sticky-form').find('.product-exist-in-cart-list[name="key"]').val(response.in_cart_key);
                    if (response?.product_variant_type === "single_variant") {
                        $(".add-to-cart-details-form")
                            .find(".product-add-to-cart-button")
                            .html(actionAddToCartBtn.data("update"));
                        $(".add-to-cart-sticky-form")
                            .find(".product-add-to-cart-button")
                            .html(actionAddToCartBtn.data("update"));
                    }

                    $(".close-quick-view-modal").click();

                    if (
                        redirectToCheckoutValue === "true" &&
                        response.redirect_to_url
                    ) {
                        setTimeout(function () {
                            location.href = response.redirect_to_url;
                        }, 100);
                    } else if (redirectToCheckoutValue === "true") {
                        setTimeout(function () {
                            location.href = url;
                        }, 100);
                    }

                    return false;
                } else if (response.status == 0) {
                    if (
                        redirectToCheckoutValue !== "false" ||
                        !redirect_to_checkout
                    ) {
                        hideProductDetailsStickySection();
                        $("#out-of-stock-modal-message").html(response.message);
                        $("#out-of-stock-modal").modal("show");
                        return false;
                    }
                }
            },
            complete: function () {
                $("#loading").hide();
            },
        });
    } else {
        Swal.fire({
            type: "info",
            title: "Cart",
            text: $("#message-please-choose-all-options").data("text"),
        });
    }
}

function commonFunctionalityForProductView() {
    $(".product-buy-now-button").on("click", function () {
        let parentForm = $(this).data("form");
        let redirectStatus = $(this).data("auth")?.toString();
        let url = $(this).data("route");
        addToCart(
            parentForm ?? ".add-to-cart-details-form",
            redirectStatus,
            url
        );
        if (redirectStatus === "false") {
            setTimeout(function () {
                location.href = url;
            }, 100);
        }
    });

    $(".product-add-to-cart-button").on("click", function () {
        let parentElement = $(this).closest(".product-cart-option-container");
        let productCartForm = parentElement.find(".addToCartDynamicForm");
        addToCart(productCartForm ?? $(".add-to-cart-details-form"));
    });

    $(".product-action-add-wishlist").on("click", function () {
        let id = $(this).data("product-id");
        addWishlist(id);
    });

    $(".product-restock-request-button").on("click", function () {
        let isLoggedIn = $(this).data("auth")?.toString();
        if (isLoggedIn === "true" || isLoggedIn === "1") {
            let parentElement = $(this).closest(
                ".product-cart-option-container"
            );
            let productCartForm = parentElement.find(".addToCartDynamicForm");
            let getFrom = $(this).data("form")?.toString();

            if (productCartForm?.length <= 0 && getFrom && getFrom !== "") {
                productCartForm = $(getFrom);
            }
            getRequestForProductRestock(productCartForm);
        } else {
            $("#login-alert-modal").modal("show");
        }
    });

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
                $("#loading").show();
            },
            success: function (response) {
                responseManager(response);
                button.attr("disabled", true);
                button.text(button.data("requested"));

                try {
                    subscribeToNotificationTopics([response?.fcm_topic]);
                } catch (e) {
                    console.log(e);
                }
            },
            complete: function () {
                $("#loading").hide();
            },
        });
    }
}

commonFunctionalityForProductView();

function checkoutFromCartList() {
    let orderNote = $("#order_note").val();
    $.post({
        url: $("#route-order-note").data("url"),
        data: {
            _token: $('meta[name="_token"]').attr("content"),
            order_note: orderNote,
        },
        beforeSend: function () {
            $("#loading").show();
        },
        success: function (response) {
            if (response.status === 0) {
                if (response.htmlView) {
                    refreshCartSummary(response.htmlView);
                    response.message.forEach(function (message) {
                        toastMagic.error(message);
                    });
                }
                handleBlockedCheckout(response.message);
                return;
            }
            location.href = response.redirect
                ? response.redirect
                : $("#route-checkout-details").data("url");
        },
        complete: function () {
            $("#loading").hide();
        },
    });
}

function orderSummaryStickyFunction() {
    const offsetElement = $(".__cart-total_sticky .proceed_to_next_button");

    if (offsetElement.length === 0) {
        return;
    }

    const stickyElement = $(".bottom-sticky3");
    const elementOffset = offsetElement.offset().top;
    const scrollTop = $(window).scrollTop();
    if (scrollTop >= elementOffset - $(window).height() + 50) {
        stickyElement.addClass("stick");
        $(".floating-btn-grp").removeClass("style-2");
    } else {
        stickyElement.removeClass("stick");
        $(".floating-btn-grp").addClass("style-2");
    }
}

$(window).on("resize", orderSummaryStickyFunction);
$(window).on("scroll", orderSummaryStickyFunction);

function cartListQuantityUpdateInit() {
    $(".action-update-cart-quantity").off("click.cartQty").on("click.cartQty", function () {
        let cartId = $(this).data("cart-id");
        let productId = $(this).data("product-id");
        let action = $(this).data("action");
        let event = $(this).data("event");
        updateCartQuantity(cartId, productId, action, event);
    });

    $(".action-update-cart-quantity-list").off("click.cartQtyList").on("click.cartQtyList", function () {
        let minimumOrderQuantity = $(this).data("minimum-order");
        let key = $(this).data("cart-id");
        let increment = $(this).data("increment");
        let event = $(this).data("event");
        updateCartQuantityList(minimumOrderQuantity, key, increment, event);
    });

    $(".action-change-update-cart-quantity-list").off("change.cartQtyInput").on("change.cartQtyInput", function () {
        let minimumOrderQuantity = $(this).data("minimum-order");
        let key = $(this).data("cart-id");
        let increment = $(this).data("increment");
        let event = $(this).data("event");
        updateCartQuantityList(minimumOrderQuantity, key, increment, event);
    });

    $(document).ready(function () {
        $(".cart_information").each(function () {
            syncShopHeadCheck($(this));
        });
    });

    $(".shop-head-check").off("change.cartHeadSync").on("change.cartHeadSync", function () {
        $(this)
            .parents(".cart_information")
            .find(".shop-item-check:not(:disabled)")
            .prop("checked", this.checked);
    });

    $(".shop-item-check").off("change.cartItemSync").on("change.cartItemSync", function () {
        syncShopHeadCheck($(this).parents(".cart_information"));
    });

    $(".shop-head-check-desktop").off("change.cartHeadSave").on("change.cartHeadSave", function () {
        getCartSelectCartItemsCheckedValues(
            '.cart_information input[type="checkbox"].shop-item-check-desktop'
        );
    });

    $(".shop-item-check-desktop").off("change.cartItemSave").on("change.cartItemSave", function () {
        getCartSelectCartItemsCheckedValues(
            '.cart_information input[type="checkbox"].shop-item-check-desktop'
        );
    });

    function getCartSelectCartItemsCheckedValues(elementSelector) {
        let checkedValues = [];
        $(elementSelector).each(function () {
            if ($(this).prop("checked")) {
                checkedValues.push($(this).val());
            }
        });
        getCartSelectCartItemsRequest(checkedValues);
    }

    function getCartSelectCartItemsRequest(checkedValues) {
        $.ajaxSetup({
            headers: {
                "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
            },
        });
        $.ajax({
            url: $("#get-cart-select-cart-items").data("route"),
            type: "POST",
            data: {
                ids: checkedValues,
            },
            beforeSend: function () {
                $("#loading").show();
            },
            success: function (response) {
                $("#cart-summary").empty().html(response.htmlView);
                cartListQuantityUpdateInit();
                cartPageControlsInit();
                $('[data-toggle="tooltip"]').tooltip();
                actionCheckoutFunctionInit();
                couponCode();
                updateNavCart();
            },
            complete: function () {
                $("#loading").hide();
            },
        });
    }
}

cartListQuantityUpdateInit();

function syncShopHeadCheck(shop) {
    let selectableItems = shop.find(".shop-item-check:not(:disabled)");

    shop.find(".shop-head-check")
        .prop("disabled", selectableItems.length === 0)
        .prop("checked", selectableItems.length > 0 && selectableItems.filter(":checked").length === selectableItems.length);
}

function actionCheckoutFunctionInit() {
    $(".action-checkout-function").off("click.checkout").on("click.checkout", function () {
        let getRoute = $("#route-action-checkout-function").data("route");
        if (getRoute && getRoute.toString() === "shop-cart") {
            checkoutFromCartList();
        } else if (getRoute && getRoute.toString() === "checkout-details") {
            checkoutFromShipping();
        } else if (getRoute && getRoute.toString() === "checkout-payment") {
            checkoutFromPayment();
        }
    });

    $(".action-set-shipping-id").off("change.checkout").on("change.checkout", function () {
        let cartGroupId = $(this).data("product-id");
        let id = $(this).val();
        setShippingId(id, cartGroupId);
    });
}

actionCheckoutFunctionInit();

function updateNavCart(retryOnFailure = true) {
    $.post(
        $("#route-cart-nav-cart").data("url"),
        {
            _token: $('meta[name="_token"]').attr("content"),
        },
        function (response) {
            $("#cart_items").html(response.data);
            cartListQuantityUpdateInit();
        }
    ).fail(function (xhr) {
        if (retryOnFailure && xhr.status !== 419) {
            setTimeout(function () {
                updateNavCart(false);
            }, 1000);
        }
    });
}

function cartQuantityInitialize() {
    $(".btn-number").click(function (e) {
        e.preventDefault();
        let fieldName = $(this).attr("data-field");
        let type = $(this).attr("data-type");
        let productType = $(this).data("producttype");
        let input = $("input[name='" + fieldName + "']");
        let productContainer = $(this).closest(
            ".product-cart-option-container"
        );
        let currentVal = parseInt(productContainer.find(".input-number").val());
        if (!isNaN(currentVal)) {
            if (type == "minus") {
                if (
                    currentVal >
                    productContainer.find(".input-number").attr("min")
                ) {
                    productContainer
                        .find(".input-number")
                        .val(currentVal - 1)
                        .change();
                }
                if (
                    parseInt(productContainer.find(".input-number").val()) ==
                    productContainer.find(".input-number").attr("min")
                ) {
                    $(this).attr("disabled", true);
                }
            } else if (type == "plus") {
                if (
                    currentVal <
                    productContainer.find(".input-number").attr("max") ||
                    productType === "digital"
                ) {
                    productContainer
                        .find(".input-number")
                        .val(currentVal + 1)
                        .change();
                } else {
                    Swal.fire({
                        icon: "error",
                        title: $("#message-cart").data("text"),
                        text: $("#message-sorry-stock-limit-exceeded").data(
                            "text"
                        ),
                    });
                    productContainer
                        .find(".btn-number")
                        .val(productContainer.find(".btn-number").attr("max"));
                    productContainer.find(".btn-number").attr("disabled", true);
                }

                if (
                    parseInt(input.val()) ==
                    productContainer.find(".input-number").attr("max") &&
                    productType === "physical"
                ) {
                    $(this).attr("disabled", true);
                }
            }
        } else {
            productContainer.find(".input-number").val(0);
        }
    });

    $(".input-number").focusin(function () {
        $(this).data("oldValue", $(this).val());
    });

    $(".input-number").change(function () {
        let productType = $(this).data("producttype");
        let minValue = parseInt($(this).attr("min"));
        let maxValue = parseInt($(this).attr("max"));
        let valueCurrent = parseInt($(this).val());
        let name = $(this).attr("name");
        let productContainer = $(this).closest(
            ".product-cart-option-container"
        );
        if (valueCurrent >= minValue) {
            $(
                ".btn-number[data-type='minus'][data-field='" + name + "']"
            ).removeAttr("disabled");
        } else {
            Swal.fire({
                icon: "error",
                title: $("#message-cart").data("text"),
                text: $("#message-minimum-order-quantity-cannot-less-than").data("text")+ " "+ minValue,
            });
            $(".input-number").val($(".input-number").attr("min"));
        }
        if (productType === "digital" || valueCurrent <= maxValue) {
            $(".btn-number[data-type='plus'][data-field='" + name + "']"
            ).removeAttr("disabled");
        } else {
            Swal.fire({
                icon: "error",
                title: $("#message-cart").data("text"),
                text: $("#message-sorry-stock-limit-exceeded").data("text"),
            });
            productContainer
                .find(".input-number")
                .val(productContainer.find(".input-number").attr("max"));
        }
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
    });
}

function debounce(func, delay) {
    let debounceTimer;
    return function () {
        let context = this;
        let args = arguments;
        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(() => func.apply(context, args), delay);
    };
}
let currentPriceRequest = null;
const debouncedGetVariantPrice = debounce(getVariantPrice, 300);

$(".add-to-cart-details-form input").on("input change", () => {
    debouncedGetVariantPrice(".add-to-cart-details-form");
});

$(".add-to-cart-sticky-form input").on("input change", () => {
    debouncedGetVariantPrice(".add-to-cart-sticky-form");
});

function updateQuantity(key, element) {
    $.post(
        $("#route-cart-updateQuantity").data("url"),
        {
            _token: $('meta[name="_token"]').attr("content"),
            key: key,
            quantity: element.value,
        },
        function (data) {
            updateNavCart();
            $("#cart-summary").empty().html(data);
            couponCode();
        }
    );
}

function updateCartQuantity(cart_id, product_id, action, event) {
    let remove_url = $("#route-cart-remove").data("url");
    let update_quantity_url = $("#route-cart-updateQuantity-guest").data("url");
    let token = $('meta[name="_token"]').attr("content");
    let product_qyt =
        parseInt($(`.cartQuantity${cart_id}`).val()) + parseInt(action);
    let cart_quantity_of = $(`.cartQuantity${cart_id}`);
    let segment_array = window.location.pathname.split("/");
    let segment = segment_array[segment_array.length - 1];

    if (cart_quantity_of.val() > cart_quantity_of.data("current-stock")) {
        cartItemRemoveFunction(remove_url, token, cart_id, segment);
        return false;
    }

    if (cart_quantity_of.val() == 0) {
        toastMagic.info($(".cannot_use_zero").data("text"));
        cart_quantity_of.val(cart_quantity_of.data("min"));
    } else if (
        cart_quantity_of.val() == cart_quantity_of.data("min") &&
        event == "minus"
    ) {
        cartItemRemoveFunction(remove_url, token, cart_id, segment);
    } else {
        if (cart_quantity_of.val() < cart_quantity_of.data("min")) {
            let min_value = cart_quantity_of.data("min");
            toastMagic.error($("#message-minimum-order-quantity-cannot-less-than").data("text") + " " + min_value);
            cart_quantity_of.val(min_value);
            updateCartQuantity(cart_id, product_id, action, event);
        } else {
            $(`.cartQuantity${cart_id}`).html(product_qyt);
            $.post(
                update_quantity_url,
                {
                    _token: token,
                    key: cart_id,
                    product_id: product_id,
                    quantity: product_qyt,
                },
                function (response) {
                    if (response["status"] == 0) {
                        toastMagic.error(response["message"]);
                    } else {
                        toastMagic.success(response["message"]);
                    }
                    $('.product-exist-in-cart-list[name="key"]').val(
                        response.in_cart_key
                    );
                    response["qty"] <= 1
                        ? $(`.quantity__minus${cart_id}`).html(
                            '<i class="fi fi-rr-trash-outlined text-danger fs-10"></i>'
                        )
                        : $(`.quantity__minus${cart_id}`).html(
                            '<i class="tio-remove fs-10"></i>'
                        );

                    $(`.cartQuantity${cart_id}`).val(response["qty"]);
                    $(`.cartQuantity${cart_id}`).html(response["qty"]);
                    $(`.cart_quantity_multiply${cart_id}`).html(
                        response["qty"]
                    );
                    $(".cart_total_amount").html(response.total_price);
                    $(".cart-total-price").html(response.total_price);
                    $(`.discount_price_of_${cart_id}`).html(
                        response["discount_price"]
                    );
                    $(`.quantity_price_of_${cart_id}`).html(
                        response["quantity_price"]
                    );
                    $(`.total_discount`).html(response["total_discount_price"]);
                    $(`.free_delivery_amount_need`).html(
                        response.free_delivery_status.amount_need
                    );
                    if (response.free_delivery_status.amount_need <= 0) {
                        $(".amount-fill-up").removeClass("d-none");
                        $(".amount-need-to-fill-up").addClass("d-none");
                    } else {
                        $(".amount-fill-up").addClass("d-none");
                        $(".amount-need-to-fill-up").removeClass("d-none");
                    }
                    const progressBar = document.querySelector(".progress-bar");
                    if (progressBar) {
                        progressBar.style.width =
                            response.free_delivery_status.percentage + "%";
                    }
                    if (response["qty"] == cart_quantity_of.data("min")) {
                        cart_quantity_of
                            .parent()
                            .find(".quantity__minus")
                            .html(
                                '<i class="fi fi-rr-trash-outlined text-danger fs-10"></i>'
                            );
                    } else {
                        cart_quantity_of
                            .parent()
                            .find(".quantity__minus")
                            .html('<i class="tio-remove fs-10"></i>');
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

function cartItemRemoveFunction(remove_url, token, cart_id, segment) {
    $.post(
        remove_url,
        {
            _token: token,
            key: cart_id,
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
            let actionAddToCartBtn = $(".product-add-to-cart-button");
            actionAddToCartBtn.html(actionAddToCartBtn.data("add"));
            $('.product-exist-in-cart-list[name="key"]').val("");
        }
    } catch (e) { }
}

$(".add-to-cart-details-form").on("submit", function (event) {
    event.preventDefault();
});

$(".add-to-cart-details-form input").on("change", () => {
    getVariantPrice(".add-to-cart-details-form");
});

$(".add-to-cart-sticky-form input").on("change", () => {
    getVariantPrice(".add-to-cart-sticky-form");
});

let checkFirstTimeVariant = true;
function getVariantPrice(formSelector = ".add-to-cart-details-form") {
    $(".btn-number").attr("disabled", false);
    if (checkValidityForVariantPrice(formSelector)) {
        $.ajaxSetup({
            headers: {
                "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
            },
        });

        if (currentPriceRequest) {
            currentPriceRequest.abort();
        }

        currentPriceRequest = $.ajax({
            type: "POST",
            url: $("#route-cart-variant-price").data("url"),
            data: $(formSelector).serializeArray().concat([
                {
                    name: "is_first_check",
                    value: checkFirstTimeVariant ? 1 : 0
                }
            ]),
            beforeSend: function () {
                $(".btn-number").attr("disabled", true);
            },
            success: function (response) {
                if (formSelector === ".add-to-cart-sticky-form" || checkFirstTimeVariant) {
                    checkFirstTimeVariant = false;
                }
                updateProductDetailsTopSection(".add-to-cart-details-form", response);
                updateProductDetailsBottomSection(".add-to-cart-sticky-form", response);
                if (response?.discount_amount > 0) {
                    if (response?.discount_type === "flat") {
                        $(formSelector).find(".discounted_badge").html(`${response?.discount}`);
                    } else {
                        $(formSelector).find(".discounted_badge").html(`- ${response?.discount}`);
                    }
                    $(formSelector).find(".discounted-badge-element").removeClass("d-none");
                } else {
                    $(formSelector).find(".discounted-badge-element").addClass("d-none");
                }

                setTimeout(() => {
                    $(".btn-number").attr("disabled", false);
                }, 1000)
            },
            complete: function () {
                setTimeout(() => {
                    $(".btn-number").attr("disabled", false);
                }, 3000)
            },
            error: function () {
                currentPriceRequest = null;
            },
        });
    }
}

$(".product-details-cart-qty").on("keypress keyup input", function (event) {
    if (parseInt($(this).val()) > $(this).attr("max")) {
        event.preventDefault();
        $(this).val($(this).attr("min") ?? 1);
        return false;
    }
});

$(".product-quantity-minus").on("click", function () {
    $(this).attr("disabled", true);
});

$(".product-quantity-plus").on("click", function () {
    $(this).attr("disabled", true);
});

function checkValidityForVariantPrice(formSelector) {
    return (
        $(formSelector).find("input[name=quantity]").val() > 0 &&
        checkAddToCartValidity(formSelector)
    );
}

let isBottomSectionUpdated = false;

function updateProductDetailsBottomSection(formSelector, response) {
    let productDetailsStickySection = $(".product-details-sticky-section");
    $(".product-bottom-section-price").text(response?.price);

    $(formSelector).find(".product-details-cart-qty").val(response?.in_cart_quantity).attr("max", response?.quantity);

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
    let actionAddToCartBtn = $(formSelector).find(".product-add-to-cart-button");
     let topAddToCartBtn = $('.add-to-cart-details-form').find(".product-add-to-cart-button");
    if (response?.in_cart_status === 1) {
        $(formSelector).find('.product-exist-in-cart-list[name="key"]').val(response?.in_cart_key);
        actionAddToCartBtn.html(actionAddToCartBtn.data("update"));
        topAddToCartBtn.html(topAddToCartBtn.data("update"));
    } else {
        $(formSelector).find('.product-exist-in-cart-list[name="key"]').val(response?.in_cart_key);
        actionAddToCartBtn.html(actionAddToCartBtn.data("add"));
    }
    if (response?.product_type?.toString() === "physical") {
        let productRestockRequestButton = $(formSelector).find(
            ".product-restock-request-button"
        );
        if (response?.quantity <= 0) {
            $(formSelector).find(".product-restock-request-section").show();
            productRestockRequestButton.removeAttr("disabled");
            $(formSelector).find(".product-add-and-buy-section").hide().removeClass("d-flex");
        } else {
            $(formSelector).find(".product-restock-request-section").hide();
            $(formSelector).find(".product-add-and-buy-section").show().addClass("d-flex");
        }
        if (response?.restock_request_status) {
            productRestockRequestButton.html(
                productRestockRequestButton.data("requested")
            );
            productRestockRequestButton.attr("disabled", true);
        } else {
            productRestockRequestButton.html(
                productRestockRequestButton.data("default")
            );
        }
    }
}

function updateProductStockStatus(formSelector, quantity) {
    let stockStatus = $(formSelector).find(".product-stock-status");
    if (stockStatus.length === 0) {
        return;
    }

    let level = Number(quantity);
    let isOut = !Number.isFinite(level) || level <= 0;
    let isLow = !isOut && level <= 10;

    stockStatus
        .removeClass("pd-stock--in pd-stock--low pd-stock--out")
        .addClass(isOut ? "pd-stock--out" : isLow ? "pd-stock--low" : "pd-stock--in")
        .text(
            isOut
                ? stockStatus.data("out-of-stock-text")
                : isLow
                ? stockStatus.data("low-stock-text")
                : stockStatus.data("in-stock-text")
        );
}

function updateProductDetailsTopSection(formSelector, response) {
    $(formSelector).find(".product-details-chosen-price-section").removeClass("d-none");
    $(formSelector).find(".product-details-chosen-price-amount").html(response?.price);

    $(formSelector).find(".product-details-cart-qty").attr("max", response?.quantity);

    updateProductStockStatus(formSelector, response?.quantity);

    if (response?.product_type?.toString() === "physical") {
        let productRestockRequestButton = $(formSelector).find(".product-restock-request-button");
        if (response?.quantity <= 0) {
            $(formSelector).find(".product-restock-request-section").show();
            productRestockRequestButton.removeAttr("disabled");
            $(formSelector).find(".product-add-and-buy-section").hide().removeClass("d-flex");
        } else {
            $(formSelector).find(".product-restock-request-section").hide();
            $(formSelector).find(".product-add-and-buy-section").show().addClass("d-flex");
        }
        if (response?.restock_request_status) {
            productRestockRequestButton.html(productRestockRequestButton.data("requested"));
            productRestockRequestButton.attr("disabled", true);
        } else {
            productRestockRequestButton.html(productRestockRequestButton.data("default"));
        }
    }

    $(formSelector).find(".product-details-cart-qty").val(response?.in_cart_quantity);
    $(formSelector).find(".product-generated-variation-code").val(response?.variation_code);
    $(formSelector).find(".product-generated-variation-text").text(response?.variation_code);

    $(formSelector).find(".discounted-unit-price").html(response?.discounted_unit_price);
    $(formSelector).find(".product-total-unit-price").html(response?.discount_amount > 0 ? response?.total_unit_price : "");

    let actionAddToCartBtn = $(formSelector).find(".product-add-to-cart-button");
    if (response?.in_cart_status === 1) {
        $(formSelector).find('.product-exist-in-cart-list[name="key"]').val(response?.in_cart_key);
        actionAddToCartBtn.html(actionAddToCartBtn.data("update"));
    } else {
        $(formSelector).find('.product-exist-in-cart-list[name="key"]').val(response?.in_cart_key);
        actionAddToCartBtn.html(actionAddToCartBtn.data("add"));
    }

    if (
        $(formSelector).find(".product-details-cart-qty").attr("min") <
        parseFloat($(formSelector).find(".product-details-cart-qty").val())
    ) {
        setTimeout(() => {
            $(formSelector).find(".btn-number[data-type='minus'][data-field='quantity']").removeAttr("disabled");
        }, 1000);
    } else {
        $(formSelector).find(".btn-number[data-type='minus'][data-field='quantity']").attr("disabled", true);
    }
}
document.addEventListener('change', function(e){
    const t = e.target;
    if (!t.matches('input[type="radio"][name="color"], input[type="radio"][name^="choice_"]')) return;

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
});
function checkAddToCartValidity(formSelector = ".add-to-cart-details-form") {
    var names = {};
    $(formSelector)
        .find("input:radio")
        .each(function () {
            names[$(this).attr("name")] = true;
        });
    var count = 0;
    $.each(names, function () {
        count++;
    });

    if ($(formSelector).find("input:radio:checked").length == count) {
        return true;
    }
    return false;
}

function updateFlashDealProgressBar() {
    let getFlashDealsTime = $("#storage-flash-deals").data("value");
    const current_time_stamp = new Date().getTime();
    const start_date = new Date(getFlashDealsTime).getTime();
    const countdownElement = document.querySelector(".cz-countdown");
    try {
        const getEndTime = countdownElement.data("countdown");
        const endTime = new Date(getEndTime).getTime();
        let time_progress =
            ((current_time_stamp - start_date) / (endTime - start_date)) * 100;
        const progress_bar = document.querySelector(".flash-deal-progress-bar");
        progress_bar.style.width = time_progress + "%";
    } catch (e) { }
}

$(".image-preview-before-upload").on("change", function () {
    let getElementId = $(this).data("preview");
    $(getElementId).attr("src", window.URL.createObjectURL(this.files[0]));
    $(getElementId).removeClass("d-none");
    $(getElementId)
        .closest(".custom_upload_input")
        .find(".placeholder-image")
        .css("opacity", "0");
});

$(document).on("ready", function () {
    if ($(".image-preview-before-upload").length) {
        $(".image-preview-before-upload").each(function () {
            if ($(this).data("image")) {
                let getElementId = $(this).data("preview");
                $(getElementId).attr("src", $(this).data("image"));
                $(getElementId).removeClass("d-none");
                $(getElementId)
                    .closest(".custom_upload_input")
                    .find(".placeholder-image")
                    .css("opacity", "0");
            }
        });
    }
});

$("#vendor-remember-input-checked").on("change", function () {
    if ($(this).is(":checked")) {
        $("#apply").removeAttr("disabled");
    } else {
        $("#apply").attr("disabled", "disabled");
    }
});

$("#exampleInputPassword, #exampleRepeatPassword").on("keyup", function () {
    let password = $("#exampleInputPassword").val();
    let passwordRepeat = $("#exampleRepeatPassword").val();
    if (password != "" && passwordRepeat != "") {
        if (password.toString() === passwordRepeat.toString()) {
            $(".pass").hide();
        } else {
            $(".pass").show();
        }
    } else {
        $(".pass").hide();
    }
});

$(".alert-insufficient-loyalty-point").on("click", function () {
    let message = $(this).data("insufficient-point");
    toastMagic.error(message);
});

$(document).on("click", ".share-on-social-media", function (e) {
    e.preventDefault();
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

var directionFromSession = $("#direction-from-session").data("value");
directionFromSession = directionFromSession ? directionFromSession : "ltr";

const themeDirection = $("html").attr("dir");

function renderOwlCarouselSilder() {
    var sync1 = $("#sync1");
    var sync2 = $("#sync2");
    var thumbnailItemClass = ".owl-item";
    var slides = sync1
        .owlCarousel({
            startPosition: 12,
            items: 1,
            loop: false,
            margin: 0,
            mouseDrag: true,
            touchDrag: true,
            pullDrag: false,
            scrollPerPage: true,
            autoplayHoverPause: false,
            nav: false,
            dots: false,
            rtl: themeDirection && themeDirection.toString() === "rtl",
        })
        .on("changed.owl.carousel", syncPosition);

    function syncPosition(el) {
        var owl_slider = $(this).data("owl.carousel");
        var loop = owl_slider.options.loop;

        if (loop) {
            var count = el.item.count - 1;
            var current = Math.round(el.item.index - el.item.count / 2 - 0.5);
            if (current < 0) {
                current = count;
            }
            if (current > count) {
                current = 0;
            }
        } else {
            var current = el.item.index;
        }

        var owl_thumbnail = sync2.data("owl.carousel");
        var itemClass = "." + owl_thumbnail.options.itemClass;

        var thumbnailCurrentItem = sync2
            .find(itemClass)
            .removeClass("synced")
            .eq(current);
        thumbnailCurrentItem.addClass("synced");

        if (!thumbnailCurrentItem.hasClass("active")) {
            var duration = 500;
            sync2.trigger("to.owl.carousel", [current, duration, true]);
        }
    }

    var thumbs = sync2
        .owlCarousel({
            startPosition: 12,
            items: 4,
            loop: false,
            margin: 10,
            autoplay: false,
            nav: false,
            dots: false,
            rtl: themeDirection && themeDirection.toString() === "rtl",
            responsive: {
                576: {
                    items: 4,
                },
                768: {
                    items: 4,
                },
                992: {
                    items: 4,
                },
                1200: {
                    items: 5,
                },
                1400: {
                    items: 5,
                },
            },
            onInitialized: function (e) {
                var thumbnailCurrentItem = $(e.target)
                    .find(thumbnailItemClass)
                    .eq(this._current);
                thumbnailCurrentItem.addClass("synced");
            },
        })
        .on("click", thumbnailItemClass, function (e) {
            e.preventDefault();
            var duration = 500;
            var itemIndex = $(e.target).parents(thumbnailItemClass).index();
            sync1.trigger("to.owl.carousel", [itemIndex, duration, true]);
        })
        .on("changed.owl.carousel", function (el) {
            var number = el.item.index;
            var owl_slider = sync1.data("owl.carousel");
            owl_slider.to(number, 500, true);
        });
    sync1.owlCarousel();
}

renderOwlCarouselSilder();

function findCountryObject(data) {
    return data.find((obj) => obj.types && obj.types.includes("country"));
}

$(".close-element-onclick-by-data").on("click", function () {
    $($(this).data("selector")).slideUp("slow").fadeOut("slow");
});
$(".password-check").on("keyup keypress change click", function () {
    let password = $(this).val();
    let passwordError = $(".password-error");
    let passwordErrorMessage = $("#password-error-message");
    switch (true) {
        case password.length < 8:
            passwordError
                .html(passwordErrorMessage.data("max-character"))
                .removeClass("d-none");
            break;
        case !/[a-z]/.test(password):
            passwordError
                .html(passwordErrorMessage.data("lowercase-character"))
                .removeClass("d-none");
            break;
        case !/[A-Z]/.test(password):
            passwordError
                .html(passwordErrorMessage.data("uppercase-character"))
                .removeClass("d-none");
            break;
        case !/\d/.test(password):
            passwordError
                .html(passwordErrorMessage.data("number"))
                .removeClass("d-none");
            break;
        case !/[@.#$!%*?&]/.test(password):
            passwordError
                .html(passwordErrorMessage.data("symbol"))
                .removeClass("d-none");
            break;
        default:
            passwordError.addClass("d-none").empty();
    }
});

function setEqualHeight(slides) {
    let maxHeight = 0;

    slides.forEach((slide) => {
        slide.style.height = "";
        if (slide.offsetHeight > maxHeight) {
            maxHeight = slide.offsetHeight;
        }
    });

    slides.forEach((slide) => {
        slide.style.height = maxHeight + "px";
    });
}

$(".footer-slider").owlCarousel({
    margin: 10,
    items: 3,
    nav: false,
    dots: false,
    loop: false,
    autoplay: false,
    rtl: themeDirection && themeDirection.toString() === "rtl",
    autoHeight: true,
    responsive: {
        768: {
            items: $(".footer-slider")?.data('item') ?? 4,
            margin: 40,
        },
    },
});

$(".footer-top-slider").owlCarousel({
    margin: 20,
    items: 2,
    nav: false,
    dots: false,
    loop: false,
    autoplay: false,
    responsiveClass: true,
    rtl: themeDirection && themeDirection.toString() === "rtl",
    autoHeight: true,
    responsive: {
        500: {
            items: 3,
        },
        768: {
            items: 4,
        },
    },
});

function sameHeight() {
    setEqualHeight(
        document.querySelectorAll(
            ".footer-slider-container .footer-slider .owl-item"
        )
    );
    setEqualHeight(document.querySelectorAll(".footer-top-slider .owl-item"));
}

sameHeight();

$(window).on("resize", sameHeight);

$(".promotional-banner-slider").owlCarousel({
    margin: 20,
    items: 1,
    nav: true,
    dots: false,
    loop: true,
    rtl: themeDirection && themeDirection.toString() === "rtl",
    responsive: {
        768: {
            items: 2,
            nav: true,
            dots: false,
            loop: true,
        },
    },
});

function playAudio() {
    document.getElementById("myAudio").play();
}

$(window).on("load", function () {
    $(".upload-file__input").on("change", function () {
        if (this.files && this.files[0]) {
            let reader = new FileReader();
            let img = $(this)
                .siblings(".upload-file__img")
                .find("img")
                .removeAttr("hidden");
            $(this)
                .siblings(".upload-file__img")
                .find(".temp-img-box")
                .remove();

            reader.onload = function (e) {
                img.attr("src", e.target.result);
            };

            reader.readAsDataURL(this.files[0]);
        }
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
$(".sidebar-overlay").on("click", function () {
    $(".cz-sidebar").removeClass("show active");
});

$(".get-session-recaptcha-auto-fill").each(function () {
    getSessionRecaptchaCode($(this).data("session"), $(this).data("input"));
});

$(".get-session-recaptcha-auto-fill").on("click", function () {
    getSessionRecaptchaCode($(this).data("session"), $(this).data("input"));
});

$(".otp-login-btn").on("click", function () {
    $(this).addClass("d-none");
    $(".manual-login-btn").removeClass("d-none");
    $(".manual-login-items").addClass("d-none");
    $(".otp-login-items").removeClass("d-none");
    $(".phone-input-with-country-picker").attr("required", true);
    $(".auth-email-input").attr("required", false);
    $(".auth-password-input").attr("required", false);
    $(".auth-login-type-input").val("otp-login");
});

$(".manual-login-btn").on("click", function () {
    $(this).addClass("d-none");
    $(".otp-login-btn").removeClass("d-none");
    $(".otp-login-items").addClass("d-none");
    $(".manual-login-items").removeClass("d-none");
    $(".phone-input-with-country-picker").attr("required", false);
    $(".auth-email-input").attr("required", true);
    $(".auth-password-input").attr("required", true);
    $(".auth-login-type-input").val("manual-login");
});

$(".customer-centralize-login-form").on("submit", async function (event) {
    event.preventDefault();

    var recaptchaContainer = document.getElementById("recaptcha_element");
    if (
        recaptchaContainer &&
        recaptchaContainer.innerHTML.trim()?.toString() !== ""
    ) {
        var response = grecaptcha.getResponse($('#recaptcha_element').attr('data-login-id'));
        if (response.length === 0) {
            toastMagic.error($("#message-please-check-recaptcha").data("text"));
            return false;
        }
    }
    $.ajax({
        url: $(this).attr("action"),
        method: $(this).attr("method"),
        data: $(this).serialize(),
        beforeSend: function () {
            $("#loading").show();
        },
        success: function (response) {
            responseManager(response);
        },
        error: function (xhr) {
            loginFailureResponseManager(xhr);
        },
        complete: function () {
            $("#loading").hide();
            const widgetId = $('#recaptcha_element').attr('data-login-id');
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
    if (response.status === "success") {
        if (response.message) {
            toastMagic.success(response.message);
        }
        if (response?.redirectRoute) {
            location.href = response.redirectRoute;
        } else if (response?.redirect_url) {
            location.href = response?.redirect_url;
        }
    } else if (response.status === "error") {
        if (response.message) {
            toastMagic.error(response.message);
        }
    } else if (response.status === "warning") {
        if (response.message) {
            toastMagic.warning(response.message);
        }
    }

    if (response.errors) {
        for (let index = 0; index < response.errors.length; index++) {
            toastMagic.error(response.errors[index].message);
        }
    } else if (response.error) {
        toastMagic.error(response.error);
    }

    if (response?.reload && !response?.redirectRoute && !response?.redirect_url) {
        location.reload();
    }
}

$(".clean-phone-input-value").on("input", function () {
    $(this).val($(this).val().replace(/\s/g, ""));
});

function productRestockStockLimitStatus(response) {
    let mainElement = $(".product-restock-stock-alert");
    mainElement.find(".title").text(response?.title);
    mainElement.find(".image").attr("width", 50).attr("src", response?.image);
    mainElement.find(".message").html(response?.body);
    mainElement.find(".product-link").removeAttr("data-link");
    mainElement.find(".product-link").attr("data-link", response?.route);
    mainElement.addClass("active");
    setTimeout(() => {
        mainElement.removeClass("active");
    }, 100000);
}

$(".product-restock-stock-close").on("click", function () {
    $(".product-restock-stock-alert").removeClass("active");
});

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

$('.form-loading-button-form').on('submit', function () {
    $(this).find('[type="submit"]').addClass('active-loading').attr('disabled', true);
    $(this).find('.form-cancel-button').attr('disabled', true);
});

function isElementVisibleInContainer($el, $container) {
    const el = $el[0];
    const container = $container[0];

    const elRect = el.getBoundingClientRect();
    const containerRect = container.getBoundingClientRect();

    return (
        elRect.top >= containerRect.top &&
        elRect.bottom <= containerRect.bottom
    );
}

function updateTooltipsBasedOnVisibility() {
    try {
        const $container = $('#chatting-messages-section');
        $container.find('[data-toggle="tooltip"]').each(function () {
            const $el = $(this);
            const isVisible = isElementVisibleInContainer($el, $container);

            const tooltipInstance = bootstrap.Tooltip.getInstance(this);

            if (isVisible) {
                if (!tooltipInstance) {
                    new bootstrap.Tooltip(this);
                }
            } else {
                if (tooltipInstance) {
                    tooltipInstance.dispose();
                }
            }
        });
    } catch (e) {
    }
}

$(document).ready(function () {
    updateTooltipsBasedOnVisibility();

    $('#chatting-messages-section').on('scroll', function () {
        updateTooltipsBasedOnVisibility();
    });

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
    initSliderWithZoom();
});

$(function () {
    let seeMoreText = $('#see-more-less').data('see-more') || 'See More';
    let seeLessText = $('#see-more-less').data('see-less') || 'See Less';

    $('.review-wrapper').each(function () {

        let wrapper = $(this);
        let textEl = wrapper.find('.review-des');
        let button = wrapper.find('.see_more_btn');
        let limit = parseInt(wrapper.attr('data-char-limit')) || 150;

        let fullText = $.trim(textEl.text());

        if (fullText.length <= limit) return;

        let shortText = fullText.substring(0, limit) + '...';

        textEl.data('full', fullText);
        textEl.data('short', shortText);

        textEl.text(shortText);
        button.text(seeMoreText).removeClass('d-none');
    });

    $(document).on('click', '.see_more_btn', function () {

        let btn = $(this);
        let wrapper = btn.closest('.review-wrapper');
        let textEl = wrapper.find('.review-des');

        if (btn.hasClass('open')) {
            textEl.text(textEl.data('short'));
            btn.removeClass('open').text(seeMoreText);
        } else {
            textEl.text(textEl.data('full'));
            btn.addClass('open').text(seeLessText);
        }

    });

});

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

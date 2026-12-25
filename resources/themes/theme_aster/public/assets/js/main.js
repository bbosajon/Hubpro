(function ($) {
    "use strict";

    $('ul.nav li a[href="#"]').on("click", function (event) {
        event.preventDefault();
    });

    var $bgImg = $("[data-bg-img]");
    $bgImg
        .css("background-image", function () {
            return 'url("' + $(this).data("bg-img") + '")';
        })
        .removeAttr("data-bg-img")
        .addClass("bg-img");

    var checkData = function (data, value) {
        return typeof data === "undefined" ? value : data;
    };

    var currentYear = new Date().getFullYear();
    $(".currentYear").html(currentYear);

    var current = location.pathname;
    var $path = current.substring(current.lastIndexOf("/") + 1);
    $(".aside-body .nav li a").each(function (e) {
        var $this = $(this);
        if ($path == $this.attr("href")) {
            $this.parent("li").addClass("active open");
            $this
                .parent("li")
                .parent("ul")
                .parent("li")
                .addClass("active sub-menu-opened");
        }
    });

    $(".aside .aside-body")
        .find(".sub-menu-opened a")
        .siblings("ul")
        .addClass("open")
        .show();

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

    function collapse() {
        $(document.body).on("click", '[data-toggle="collapse"]', function (e) {
            e.preventDefault();
            var target = "#" + $(this).data("target");

            $(this).toggleClass("collapsed");
            $(target).slideToggle();
        });
    }
    collapse();

    $(window).on("load", function () {
        $(".togglePassword").on("click", function (e) {
            const password = $(this).siblings(".form-control");
            password.attr("type") === "password"
                ? $(this)
                      .addClass("bi-eye-fill")
                      .removeClass("bi-eye-slash-fill")
                : $(this)
                      .addClass("bi-eye-slash-fill")
                      .removeClass("bi-eye-fill");
            const type =
                password.attr("type") === "password" ? "text" : "password";
            password.attr("type", type);
        });
    });

    $("[data-date]").each(function (_, value) {
        let dataDate = $(value).data("date");

        function countdownTimer() {
            var endTime = new Date(dataDate || "2 Feb 2025");
            endTime = Date.parse(endTime) / 1000;

            var now = new Date();
            now = Date.parse(now) / 1000;

            var timeLeft = endTime - now;

            if (timeLeft <= 0) {
                clearInterval(timer);
                return;
            }

            var days = Math.floor(timeLeft / 86400);
            var hours = Math.floor((timeLeft - days * 86400) / 3600);
            var minutes = Math.floor(
                (timeLeft - days * 86400 - hours * 3600) / 60
            );
            var seconds = Math.floor(
                timeLeft - days * 86400 - hours * 3600 - minutes * 60
            );

            if (days < 10) {
                days = "0" + days;
            }
            if (hours < 10) {
                hours = "0" + hours;
            }
            if (minutes < 10) {
                minutes = "0" + minutes;
            }
            if (seconds < 10) {
                seconds = "0" + seconds;
            }

            $(value)
                .find(".days")
                .html(
                    `<span class="countdown-count">${days}</span><span class="countdown-text">Days</span>`
                );
            $(value)
                .find(".hours")
                .html(
                    `<span class="countdown-count">${hours}</span><span class="countdown-text">Hours</span>`
                );
            $(value)
                .find(".minutes")
                .html(
                    `<span class="countdown-count">${minutes}</span><span class="countdown-text">Mins</span>`
                );
            $(value)
                .find(".seconds")
                .html(
                    `<span class="countdown-count">${seconds}</span><span class="countdown-text">Sec</span>`
                );
        }

        countdownTimer();

        var timer = setInterval(countdownTimer, 1000);
    });

    function getSwiperViewportItems($slider) {
        var items = parseFloat(checkData($slider.data("swiper-items"), 1)) || 1;
        var breakpoints = checkData($slider.data("swiper-breakpoints"), {});
        var viewportWidth = window.innerWidth;

        Object.keys(breakpoints)
            .map(Number)
            .sort(function (a, b) {
                return a - b;
            })
            .forEach(function (breakpoint) {
                if (viewportWidth >= breakpoint && breakpoints[breakpoint].slidesPerView) {
                    items = parseFloat(breakpoints[breakpoint].slidesPerView) || items;
                }
            });

        return items;
    }

    function presizeSwipers($sliders) {
        $sliders.each(function () {
            var $t = $(this);
            this.style.setProperty("--swiper-preview-items", getSwiperViewportItems($t));
            this.style.setProperty("--swiper-preview-gap", checkData($t.data("swiper-margin"), 0) + "px");
        });
    }

    presizeSwipers($(".swiper"));

    function initSwipers($sliders) {
        $sliders.each(function () {
            var $t = $(this);
            new Swiper($t[0], {
                slidesPerView: checkData($t.data("swiper-items"), 1),
                spaceBetween: checkData($t.data("swiper-margin"), 0),
                loop: checkData($t.data("swiper-loop"), false),
                autoHeight: checkData($t.data("swiper-auto-height"), false),
                breakpoints: checkData($t.data("swiper-breakpoints"), {}),
                centeredSlides: checkData($t.data("swiper-center"), false),
                speed: checkData($t.data("swiper-speed"), 1200),
                direction: checkData($t.data("swiper-direction"), "horizontal"),
                effect: checkData($t.data("swiper-effect"), "slide"),
                observer: checkData($t.data("swiper-observer"), true),
                observeParents: checkData($t.data("swiper-observe-parents"), true),
                watchOverflow: true,
                preloadImages: checkData($t.data("swiper-preload-images"), true),
                updateOnImagesReady: checkData($t.data("swiper-preload-images"), true),
                autoplay: checkData($t.data("swiper-autoplay"), false)
                    ? {
                          delay: checkData($t.data("swiper-delay"), 3000),
                          disableOnInteraction: false,
                          pauseOnMouseEnter: true,
                      }
                    : false,
                navigation: {
                    nextEl: checkData(
                        $t.data("swiper-navigation-next"),
                        ".swiper-button-next"
                    ),
                    prevEl: checkData(
                        $t.data("swiper-navigation-prev"),
                        ".swiper-button-prev"
                    ),
                },
                pagination: {
                    el: checkData(
                        $t.data("swiper-pagination-el"),
                        ".swiper-pagination"
                    ),
                    dynamicBullets: checkData(
                        $t.data("swiper-pagination-dynamic-bullets"),
                        true
                    ),
                    clickable: checkData(
                        $t.data("swiper-pagination-clickable"),
                        true
                    ),
                },
                on: {
                    init: function () {
                        handleSwiperButtonVisibility(this);

                        var minHeight = 0;
                        for (var i = 0; i < this.slides.length; i++) {
                            minHeight = Math.max(minHeight, this.slides[i].clientHeight);
                        }
                        for (var i = 0; i < this.slides.length; i++) {
                            this.slides[i].style.minHeight = minHeight + "px";
                        }

                        var swiper = this;
                        setTimeout(function () {
                            try {
                                swiper.update();
                                handleSwiperButtonVisibility(swiper);
                            } catch (e) {}
                        }, 60);
                    },
                    imagesReady: function () {
                        try {
                            this.update();
                            handleSwiperButtonVisibility(this);
                        } catch (e) {}
                    },
                    resize: function () {
                        handleSwiperButtonVisibility(this);
                    },
                    reachEnd: function () {
                        let swiper = this;

                        if (swiper.params.autoplay) return;

                        if (swiper.isResetting) return;
                        swiper.isResetting = true;

                        setTimeout(() => {
                            swiper.slideTo(0, 3000, false);

                            setTimeout(() => {
                                swiper.isResetting = false;
                            }, 3000);
                        }, 2000);
                    },
                }
            });
        });
    }

    $(function () {
        initSwipers($(".swiper"));
    });

    function handleSwiperButtonVisibility(swiper) {
        var $el = $(swiper.el);
        var $nextBtn = $($el.data("swiper-navigation-next"));
        var $prevBtn = $($el.data("swiper-navigation-prev"));

        var wrapperEl = swiper.wrapperEl;
        var totalSlidesWidth = wrapperEl.scrollWidth;
        var visibleWidth = swiper.width;

        if (totalSlidesWidth > visibleWidth) {
            $nextBtn.show();
            $prevBtn.show();
        } else {
            $nextBtn.hide();
            $prevBtn.hide();
        }
    }

    function bindPreventDefault($elements) {
        $elements.on("click", function (e) {
            e.preventDefault();
        });
    }

    bindPreventDefault($(".preventDefault"));

    var svgDocumentRequests = {};

    function getSvgDocument(url) {
        if (!svgDocumentRequests[url]) {
            svgDocumentRequests[url] = jQuery.get(url, null, null, "xml");
            svgDocumentRequests[url].fail(function () {
                delete svgDocumentRequests[url];
            });
        }

        return svgDocumentRequests[url];
    }

    function inlineSvgImages($images) {
        $images.each(function () {
            var $img = jQuery(this);
            var imgID = $img.attr("id");
            var imgClass = $img.attr("class");
            var imgURL = $img.attr("src");

            getSvgDocument(imgURL).done(function (data) {
                var $svg = jQuery(data).find("svg").clone();

                if (typeof imgID !== "undefined") {
                    $svg = $svg.attr("id", imgID);
                }
                if (typeof imgClass !== "undefined") {
                    $svg = $svg.attr("class", imgClass + " replaced-svg");
                }

                $svg = $svg.removeAttr("xmlns:a");

                if (
                    !$svg.attr("viewBox") &&
                    $svg.attr("height") &&
                    $svg.attr("width")
                ) {
                    $svg.attr(
                        "viewBox",
                        "0 0 " + $svg.attr("height") + " " + $svg.attr("width")
                    );
                }

                $img.replaceWith($svg);
            });
        });
    }

    inlineSvgImages($("img.svg"));

    window.initThemeContent = function (scope) {
        var $scope = $(scope);
        var $sliders = $scope.find(".swiper").addBack(".swiper");

        presizeSwipers($sliders);
        initSwipers($sliders);
        bindPreventDefault($scope.find(".preventDefault").addBack(".preventDefault"));
        inlineSvgImages($scope.find("img.svg"));
    };

    var quickviewSliderThumb = new Swiper(".quickviewSliderThumb", {
        spaceBetween: 10,
        slidesPerView: "auto",
        freeMode: true,
        watchSlidesVisibility: true,
        watchSlidesProgress: true,
        autoplay: {
            delay: 5000,
            disableOnInteraction: false,
        },
        navigation: {
            nextEl: ".swiper-quickview-button-next",
            prevEl: ".swiper-quickview-button-prev",
        },
    });
    var quickviewSlider = new Swiper(".quickviewSlider", {
        autoplay: {
            delay: 5000,
            disableOnInteraction: false,
        },
        thumbs: {
            swiper: quickviewSliderThumb,
        },
    });

    var quickviewSliderThumb2 = new Swiper(".quickviewSliderThumb2", {
        spaceBetween: 10,
        slidesPerView: "auto",
        freeMode: true,
        watchSlidesVisibility: true,
        centeredSlides: false,
        autoplay: {
            delay: 5000,
            disableOnInteraction: false,
        },
        navigation: {
            nextEl: ".swiper-quickview-button-next",
            prevEl: ".swiper-quickview-button-prev",
            clickable: true,
        },
    });

    var quickviewSlider2 = new Swiper(".quickviewSlider2", {
        autoplay: {
            delay: 5000,
            disableOnInteraction: false,
        },
        thumbs: {
            swiper: quickviewSliderThumb2,
        },
    });

    $(".quickviewSlider2").on("mouseenter", function () {
        quickviewSlider2_stop();
    });
    $(".quickviewSlider2").on("mouseleave", function () {
        quickviewSlider2_start();
    });

    $(".quickviewSliderThumb2").on("mouseenter", function () {
        quickviewSlider2_stop();
    });
    $(".quickviewSliderThumb2").on("mouseleave", function () {
        quickviewSlider2_start();
    });

    function quickviewSlider2_stop() {
        quickviewSlider2.autoplay.stop();
        quickviewSliderThumb2.autoplay.stop();
    }

    function quickviewSlider2_start() {
        quickviewSlider2.autoplay.start();
        quickviewSliderThumb2.autoplay.start();
    }

    $(document).ready(function () {
        var rangeOne = $('input[name="rangeOne"]'),
            rangeTwo = $('input[name="rangeTwo"]'),
            outputOne = $("#min_price"),
            outputTwo = $("#max_price"),
            inclRange = $(".incl-range"),
            updateView = function () {
                if ($(this).attr("name") === "rangeOne") {
                    outputOne.val($(this).val());
                } else {
                    outputTwo.val($(this).val());
                }
                if (parseInt(rangeOne.val()) > parseInt(rangeTwo.val())) {
                    inclRange.css({
                        "inline-size":
                            ((rangeOne.val() - rangeTwo.val()) /
                                $(this).attr("max")) *
                                100 +
                            "%",
                        "inset-inline-start":
                            (rangeTwo.val() / $(this).attr("max")) * 100 + "%",
                    });
                } else {
                    inclRange.css({
                        "inline-size":
                            ((rangeTwo.val() - rangeOne.val()) /
                                $(this).attr("max")) *
                                100 +
                            "%",
                        "inset-inline-start":
                            (rangeOne.val() / $(this).attr("max")) * 100 + "%",
                    });
                }
            };

        updateView.call(rangeOne);
        updateView.call(rangeTwo);

        $('input[type="range"]').on({
            mouseup: function () {
                $(this).blur();
            },
            "mousedown input": function () {
                updateView.call(this);
            },
        });
    });

    $(".cookies").on("click", ".btn", function (e) {
        e.preventDefault();
        $(this).parents(".cookies").removeClass("active");
    });

    $(".cookies").removeClass("active");

    const OFFER_BAR_HIDE_DURATION = 600000;

    $(".offer-bar-close").on("click", function (e) {
        $(this).parents(".offer-bar").slideUp("fast");
        localStorage.setItem("offerBarHideUntil", Date.now() + OFFER_BAR_HIDE_DURATION);
    });

    $(".focus-input").on("focus", function () {
        $(this).parents(".focus-border").addClass("border-dark");
    });
    $(".focus-input").on("blur", function () {
        $(this).parents(".focus-border").removeClass("border-dark");
    });

    $(".see-more-details").on("click", function () {
        $(this)
            .parent()
            .siblings(".details-content-wrap")
            .toggleClass("custom-height active");
        $(this)
            .parent()
            .siblings(".details-content-wrap")
            .hasClass("custom-height")
            ? $(this).html($("#all-msg-container").data("seemore"))
            : $(this).html($("#all-msg-container").data("afterextend"));
    });

    $(".billing-address-checkbox").on("change", function () {
        if ($(this).prop("checked")) {
            $(".toggle-billing-address").slideUp();
            $(".save-billing-address").hide();
        } else {
            $(".toggle-billing-address").slideDown();
            $(".save-billing-address").show();
        }
    });

    $(document).ready(function () {
        $(".product-view-option input[name=product_view]").on(
            "change",
            function () {
                if ($(this).val() === "list-view") {
                    $("#filtered-products")
                        .addClass("product-list-view")
                        .find('[class^="col-"]')
                        .removeClass("col-xxl-2 col-xl-3 col-md-4 col-sm-6")
                        .addClass("col-xl-4 col-md-6");
                } else {
                    $("#filtered-products")
                        .removeClass("product-list-view")
                        .find('[class^="col-"]')
                        .removeClass("col-xl-4 col-md-6")
                        .addClass("col-xxl-2 col-xl-3 col-md-4 col-sm-6");
                }
            }
        );
    });

    $(document).ready(function () {
        $(".otp-form button[type=submit]").attr("disabled", true);
        $(".otp-form *:input[type!=hidden]:first").focus();
        let otp_fields = $(".otp-form .otp-field"),
            otp_value_field = $(".otp-form .otp-value");
        otp_fields
            .on("input", function (e) {
                $(this).val(
                    $(this)
                        .val()
                        .replace(/[^0-9]/g, "")
                );
                let otp_value = "";
                otp_fields.each(function () {
                    let field_value = $(this).val();
                    if (field_value != "") otp_value += field_value;
                });
                otp_value_field.val(otp_value);
                if (otp_value.length === 6) {
                    $(".otp-form button[type=submit]").attr("disabled", false);
                } else {
                    $(".otp-form button[type=submit]").attr("disabled", true);
                }

                if (otp_value.length === 6) {
                    $(".otp-form .button-type-submit").attr("disabled", false);
                } else {
                    $(".otp-form .button-type-submit").attr("disabled", true);
                }
            })
            .on("keyup", function (e) {
                let key = e.keyCode || e.charCode;
                if (key == 8 || key == 46 || key == 37 || key == 40) {
                    $(this).prev().focus();
                } else if (key == 38 || key == 39 || $(this).val() != "") {
                    $(this).next().focus();
                }
            })
            .on("paste", function (e) {
                let paste_data = e.originalEvent.clipboardData.getData("text");
                let paste_data_splitted = paste_data.split("");
                $.each(paste_data_splitted, function (index, value) {
                    otp_fields.eq(index).val(value);
                });
            });
        $(".otp-resend-btn").attr("disabled", false);
    });

    function countdown() {
        var counter = $(".verifyCounter");
        var seconds = counter.data("second");
        function tick() {
            var m = Math.floor(seconds / 60);
            var s = seconds % 60;
            seconds--;
            counter.html(m + ":" + (s < 10 ? "0" : "") + String(s));
            if (seconds > 0) {
                setTimeout(tick, 1000);
                $(".resend-otp-button").attr("disabled", true);
                $(".resend_otp_custom").slideDown();
            } else {
                $(".resend-otp-button").removeAttr("disabled");
                $(".verifyCounter").html("0:00");
                $(".resend_otp_custom").slideUp();
            }
        }
        tick();
    }
    countdown();

    $(".toggle-filter").on("click", function () {
        $(".filter-toggle-aside").toggleClass("active");
        $(".aside").removeClass("active");
        $(".filter-toggle-aside .card-body").toggleClass("custom-scrollbar");
    });
    $(".filter-aside-close").on("click", function () {
        $(".filter-toggle-aside").removeClass("active");
        $(".filter-toggle-aside .card-body").removeClass("custom-scrollbar");
    });

    $(".toggle-shipping-saved-addresses").on("click", function () {
        $(".shipping-saved-addresses").slideToggle("slow");
        $(this).toggleClass("arrow-up");
    });

    $(".toggle-billing-saved-addresses").on("click", function () {
        $(".billing-saved-addresses").slideToggle("slow");
        $(this).toggleClass("arrow-up");
    });

    $(".profile-menu-toggle").on("click", function () {
        $(this)
            .parents(".card")
            .find(".profile-menu-aside")
            .toggleClass("active");
    });
    $(".profile-menu-aside-close").on("click", function () {
        $(".profile-menu-aside").removeClass("active");
    });

    $(window).on("load", function () {
        $(".stopPropagation").on("click", function (e) {
            e.stopPropagation();
        });
    });

    $(document).ready(function () {
        const tabFunction = function () {
            $(".show-more--content").each(function () {
                const button = $(this)
                    .closest(".tab-pane")
                    .find(".see-more-details, .see-more-details-review");

                $(this).addClass("custom-height");
                const isOverflowing = this.scrollHeight > this.clientHeight + 1;

                $(this).toggleClass("custom-height active", isOverflowing);
                button.toggle(isOverflowing);
            });
        };
        tabFunction();
        $('[data-bs-toggle="tab"]').on("shown.bs.tab", function (e) {
            tabFunction();
        });

        $(".products-aside-categories-list .categories-form-check").each(function () {
            const $this = $(this);
            if (
                $this.children(".categories-form-check-inner").find("input").is(":checked")
            ) {
                $this.children(".categories-form-subgroup").show();
            } else {
                $this.children(".categories-form-subgroup").hide();
                $this.children(".categories-form-subgroup").find("input").prop("checked", false);
            }
            $this
                .children(".categories-form-check-inner")
                .find("input")
                .on("change", function () {
                    if (
                        $this.children(".categories-form-check-inner").find("input").is(":checked")
                    ) {
                        $this.children(".categories-form-subgroup").slideDown(300);
                    } else {
                        $this.children(".categories-form-subgroup").slideUp(300);
                        $this.children(".categories-form-subgroup").find("input").prop("checked", false);
                    }
                });
        });
    });

    function initTooltipsFor(elements) {
        elements.forEach(el => {
            if (!el._tooltip) {
                el._tooltip = new bootstrap.Tooltip(el, { trigger: 'hover' });
            }
        });
    }

    initTooltipsFor(document.querySelectorAll('[data-bs-toggle="tooltip"]'));

    const observer = new MutationObserver((mutationsList) => {
        for (let mutation of mutationsList) {
            if (mutation.type === 'childList') {
                mutation.addedNodes.forEach(node => {
                    if (node.nodeType === 1) {
                        if (node.matches('[data-bs-toggle="tooltip"]')) {
                            initTooltipsFor([node]);
                        }
                        const tooltipChildren = node.querySelectorAll('[data-bs-toggle="tooltip"]');
                        if (tooltipChildren.length) {
                            initTooltipsFor(tooltipChildren);
                        }
                    }
                });
            }
        }
    });

    observer.observe(document.body, { childList: true, subtree: true });

    const ModalManager = (() => {
        let modalStack = [];
        const baseZIndex = 1050;

        function open(selector) {
            const modalEl = document.querySelector(selector);
            if (!modalEl) return;

            bootstrap.Modal.getOrCreateInstance(modalEl, {
                backdrop: 'static',
                keyboard: false
            }).show();
        }

        document.addEventListener('show.bs.modal', event => {
            const modal = event.target;
            modalStack.push(modal);

            const level = modalStack.length;
            const zIndex = baseZIndex + level * 10;
            modal.style.zIndex = zIndex;

            const backdrops = document.querySelectorAll('.modal-backdrop');
            backdrops.forEach((backdrop, index) => {
                backdrop.style.zIndex = baseZIndex + (index + 1) * 10 - 1;
                backdrop.classList.add('stacked');
            });
        });

        document.addEventListener('hidden.bs.modal', event => {
            const modal = event.target;
            const index = modalStack.indexOf(modal);
            if (index > -1) modalStack.splice(index, 1);
        });

        document.addEventListener('click', e => {
            const btn = e.target.closest('.open-modal');
            if (!btn) return;

            const selector = btn.dataset.modal;
            if (!selector) return;

            open(selector);
        });

        return { open };
    })();
})(jQuery);

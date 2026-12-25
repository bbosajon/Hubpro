let placeholderImageUrl = '';
let iconPath = '';

(function () {
    'use strict';

    var configElement = document.getElementById('main-script-config');
    var config = configElement ? JSON.parse(configElement.textContent) : {};
    placeholderImageUrl = config.placeholderImageUrl || '';
    iconPath = config.iconPath || '';

    document.addEventListener("DOMContentLoaded", () => {
    document.querySelectorAll('.traking-slide-wrap').forEach(wrapper => {
        const container = wrapper.querySelector('.nav');
        if (!container) return;

        const btnPrevWrap = wrapper.querySelector('.button-prev');
        const btnNextWrap = wrapper.querySelector('.button-next');
        const item = wrapper.querySelector('.traking-item');

        wrapper.querySelectorAll('.traking-item').forEach(el => {
            el.style.flex = '0 0 auto';
        });
        function updateArrows() {
            const hasOverflow = container.scrollWidth > container.clientWidth;
            if (!hasOverflow) {
                btnPrevWrap?.style.setProperty('display', 'none');
                btnNextWrap?.style.setProperty('display', 'none');
                return;
            }
            const atStart = container.scrollLeft <= 0;
            const atEnd = container.scrollLeft + container.clientWidth >= container.scrollWidth - 1;
            btnPrevWrap?.style.setProperty('display', atStart ? 'none' : 'flex');
            btnNextWrap?.style.setProperty('display', atEnd ? 'none' : 'flex');
        }
        wrapper.querySelector('.btn-click-prev')?.addEventListener('click', () => {
            const itemWidth = item?.offsetWidth || 0;
            container.scrollBy({ left: -itemWidth, behavior: 'smooth' });
        });
        wrapper.querySelector('.btn-click-next')?.addEventListener('click', () => {
            const itemWidth = item?.offsetWidth || 0;
            container.scrollBy({ left: itemWidth, behavior: 'smooth' });
        });
        container.addEventListener('scroll', updateArrows);
        window.addEventListener('resize', updateArrows);
        new MutationObserver(updateArrows).observe(container, { childList: true, subtree: true });
        new ResizeObserver(updateArrows).observe(container);
        updateArrows();
    });
    });

    $('.delete-action').on('click', function () {
        Swal.fire({
            title: config.confirmTitle,
            text: $(this).data('message'),
            type: 'warning',
            showCancelButton: true,
            cancelButtonColor: 'default',
            confirmButtonColor: config.primaryColor,
            cancelButtonText: config.confirmNo,
            confirmButtonText: config.confirmYes,
            reverseButtons: true
        }).then((result) => {
            if (result.value) {
                submitDeleteAction($(this).data('action'), $(this).data('method'));
            }
        })
    })

    function submitDeleteAction(action, method) {
        if (!method) {
            location.href = action;
            return;
        }

        let form = $('<form>', {method: 'POST', action: action})
            .append($('<input>', {type: 'hidden', name: '_token', value: $('meta[name="_token"]').attr('content')}));

        if (String(method).toUpperCase() !== 'POST') {
            form.append($('<input>', {type: 'hidden', name: '_method', value: method}));
        }

        form.appendTo('body').submit();
    }

    var cookieSection = $('#cookie-section');
    $(document).on('click', '#cookie-accept', function () {
        document.cookie = '6valley_cookie_consent=accepted; max-age=' + 60 * 60 * 24 * 30;
        cookieSection.hide();
    });
    $(document).on('click', '#cookie-reject', function () {
        document.cookie = '6valley_cookie_consent=reject; max-age=' + 60 * 60 * 24;
        cookieSection.hide();
    });

    function buildCookieContent() {
        var content = $('<div class="cookies active absolute-white py-4"><div class="container"><h4 class="absolute-white mb-3"></h4><p></p><div class="d-flex gap-3 justify-content-end mt-4"><button type="button" class="btn absolute-white btn-link" id="cookie-reject"></button><button type="button" class="btn btn-primary" id="cookie-accept"></button></div></div></div>');
        content.find('h4').text(config.cookieTitle);
        content.find('p').text(config.cookieText);
        content.find('#cookie-reject').text(config.cookieReject);
        content.find('#cookie-accept').text(config.cookieAccept);
        return content;
    }

    $(document).ready(function () {
        if (document.cookie.indexOf("6valley_cookie_consent=accepted") !== -1) {
            cookieSection.hide();
        } else if (document.cookie.indexOf("6valley_cookie_consent=reject") !== -1) {
            cookieSection.hide();
        } else {
            cookieSection.empty().append(buildCookieContent()).show();
        }
    });

    if (config.guest) {
        $(document).ready(function () {
            const currentUrl = new URL(window.location.href);
            const referral_code_parameter = new URLSearchParams(currentUrl.search).get("referral_code");

            if (referral_code_parameter) {
                $('#registerModal').modal('show');
                let referralCode = $('#referral_code');
                if (referralCode.length) {
                    referralCode.val(referral_code_parameter);
                }
            }
        });
    }

    let errorMessages = {
        valueMissing: $('.please_fill_out_this_field').data('text')
    };

    $('input').each(function () {
        let $el = $(this);
        $el.on('invalid', function (event) {
            let target = event.target,
                validity = target.validity;
            target.setCustomValidity("");
            if (!validity.valid) {
                if (validity.valueMissing) {
                    target.setCustomValidity($el.data('errorRequired') || errorMessages.valueMissing);
                }
            }
        });
    });

    $('textarea').each(function () {
        let $el = $(this);
        $el.on('invalid', function (event) {
            let target = event.target,
                validity = target.validity;
            target.setCustomValidity("");
            if (!validity.valid) {
                if (validity.valueMissing) {
                    target.setCustomValidity($el.data('errorRequired') || errorMessages.valueMissing);
                }
            }
        });
    });

    $(function () {
        $(".price-range-wrapper").each(function () {

            let wrapper = $(this);
            let slider = wrapper.find(".price_range_slider");
            let minThumb = wrapper.find(".thumb_min");
            let maxThumb = wrapper.find(".thumb_max");
            let range = wrapper.find(".slider-range");
            let minInput = wrapper.find(".min_price");
            let maxInput = wrapper.find(".max_price");

            let sliderMin = slider.data('min-value') ?? 0;
            let sliderMax = slider.data('max-value') ?? 100000;

            let minValue = sliderMin;
            let maxValue = sliderMax;

            let isRtl = $('html').attr('dir') === 'rtl';

            function clamp(value, min, max) {
                return Math.min(Math.max(value, min), max);
            }

            function updateSlider() {
                let sliderWidth = slider.width();

                let minLeft = ((minValue - sliderMin) / (sliderMax - sliderMin)) * sliderWidth;
                let maxLeft = ((maxValue - sliderMin) / (sliderMax - sliderMin)) * sliderWidth;

                if (isRtl) {
                    minLeft = sliderWidth - minLeft;
                    maxLeft = sliderWidth - maxLeft;
                }

                minThumb.css(isRtl ? "right" : "left", minLeft + "px");
                maxThumb.css(isRtl ? "right" : "left", maxLeft + "px");

                range.css({
                    [isRtl ? 'right' : 'left']: Math.min(minLeft, maxLeft) + "px",
                    width: Math.abs(maxLeft - minLeft) + "px",
                });

                minInput.val(minValue);
                maxInput.val(maxValue);
            }

            function handleDrag(thumb, isMinThumb) {

                thumb.on("mousedown touchstart", function (e) {

                    e.preventDefault();
                    let startX = e.pageX || e.originalEvent.touches[0].pageX;
                    let startValue = isMinThumb ? minValue : maxValue;
                    let sliderWidth = slider.width();

                    $(document).on("mousemove.slider touchmove.slider", function (e) {

                        let pageX = e.pageX || e.originalEvent.touches[0].pageX;
                        let deltaX = isRtl ? (startX - pageX) : (pageX - startX);
                        let valueChange = (deltaX / sliderWidth) * (sliderMax - sliderMin);

                        let newValue = clamp(startValue + valueChange, sliderMin, sliderMax);
                        newValue = Math.round(newValue);

                        if (isMinThumb) {
                            minValue = Math.min(newValue, maxValue);
                        } else {
                            maxValue = Math.max(newValue, minValue);
                        }

                        updateSlider();
                    });

                    $(document).on("mouseup.slider touchend.slider", function () {
                        $(document).off(".slider");
                    });
                });
            }

            minInput.on("input", function () {
                let val = parseInt($(this).val(), 10);
                if (!isNaN(val)) {
                    minValue = clamp(val, sliderMin, maxValue);
                    updateSlider();
                }
            });

            maxInput.on("input", function () {
                let val = parseInt($(this).val(), 10);
                if (!isNaN(val)) {
                    maxValue = clamp(val, minValue, sliderMax);
                    updateSlider();
                }
            });

            handleDrag(minThumb, true);
            handleDrag(maxThumb, false);

            updateSlider();
        });

        $('.duration_range_slider').each(function () {

            let slider = $(this);
            let wrapper = slider.closest('.price-range-wrapper');

            let minThumb = wrapper.find(".duration_thumb_min");
            let maxThumb = wrapper.find(".duration_thumb_max");
            let range = wrapper.find(".duration_slider_range");
            let minInput = wrapper.find(".duration_min");
            let maxInput = wrapper.find(".duration_max");
            let typeSelect = wrapper.find(".duration_time_type");

            let sliderMin = slider.data('min-value') ?? 0;

            let maxMin = slider.data('max-min');
            let maxHour = slider.data('max-hour');
            let maxDay = slider.data('max-day');

            let sliderMax = maxMin;

            let minValue = sliderMin;
            let maxValue = sliderMax;

            let isRtl = $('html').attr('dir') === 'rtl';

            function clamp(value, min, max) {
                return Math.min(Math.max(value, min), max);
            }

            function updateSlider() {
                let sliderWidth = slider.width();
                if (sliderMax === sliderMin) return;

                let percentMin = (minValue - sliderMin) / (sliderMax - sliderMin);
                let percentMax = (maxValue - sliderMin) / (sliderMax - sliderMin);

                let minLeft = percentMin * sliderWidth;
                let maxLeft = percentMax * sliderWidth;

                if (isRtl) {
                    minLeft = sliderWidth - minLeft;
                    maxLeft = sliderWidth - maxLeft;
                }

                minThumb.css(isRtl ? "insetInlineEnd" : "insetInlineStart", minLeft + "px");
                maxThumb.css(isRtl ? "insetInlineEnd" : "insetInlineStart", maxLeft + "px");

                range.css({
                    [isRtl ? 'insetInlineEnd' : 'insetInlineStart']: Math.min(minLeft, maxLeft) + "px",
                    width: Math.abs(maxLeft - minLeft) + "px",
                });

                minInput.val(minValue);
                maxInput.val(maxValue);
            }

            function updateMaxByType() {
                let type = typeSelect.val();

                if (type === 'min') sliderMax = maxMin;
                else if (type === 'hour') sliderMax = maxHour;
                else if (type === 'day') sliderMax = maxDay;

                minValue = sliderMin;
                maxValue = sliderMax;

                slider.attr('data-max-value', sliderMax);

                updateSlider();
            }

            function handleDrag(thumb, isMinThumb) {

                thumb.on("mousedown touchstart", function (e) {
                    e.preventDefault();

                    let startX = e.pageX || e.originalEvent.touches[0].pageX;
                    let startValue = isMinThumb ? minValue : maxValue;

                    $(document).on("mousemove.slider touchmove.slider", function (e) {

                        let pageX = e.pageX || e.originalEvent.touches[0].pageX;
                        if (!pageX) return;

                        let sliderWidth = slider.width();
                        let currentMax = sliderMax;

                        let deltaX = isRtl ? (startX - pageX) : (pageX - startX);
                        let valueChange = (deltaX / sliderWidth) * (currentMax - sliderMin);

                        let newValue = clamp(Math.round(startValue + valueChange), sliderMin, currentMax);

                        if (isMinThumb) {
                            minValue = Math.min(newValue, maxValue);
                        } else {
                            maxValue = Math.max(newValue, minValue);
                        }

                        updateSlider();
                    });

                    $(document).on("mouseup.slider touchend.slider", function () {
                        $(document).off(".slider");
                    });
                });
            }

            minInput.on("input", function () {
                let val = parseInt($(this).val());
                if (!isNaN(val)) {
                    minValue = clamp(val, sliderMin, maxValue);
                    updateSlider();
                }
            });

            maxInput.on("input", function () {
                let val = parseInt($(this).val());
                if (!isNaN(val)) {
                    maxValue = clamp(val, minValue, sliderMax);
                    updateSlider();
                }
            });

            typeSelect.on("change", function () {
                updateMaxByType();
            });

            handleDrag(minThumb, true);
            handleDrag(maxThumb, false);

            updateMaxByType();

            $(window).on("resize", updateSlider);

            wrapper.closest("form").on("reset", function () {
                setTimeout(() => {
                    minValue = sliderMin;
                    updateMaxByType();
                }, 10);
            });

        });
    });

    $(document).on("click", ".view_btn", function (e) {
        e.preventDefault();
        e.stopImmediatePropagation();

        let $card = $(this).closest(".upload-file");
        let $img = $card.find("img.upload-file-img");

        let actualSrc = $img.attr("src") || $img.attr("data-src") || $img.attr("data-default-src");

        if (actualSrc && actualSrc.length > 5) {
            let modalElement = document.getElementById('imageModal');

            if (modalElement) {
                $(modalElement).find(".imageModal_img").attr("src", actualSrc);
                $(modalElement).find(".download_btn").attr("href", actualSrc);

                try {
                    let myModal = new bootstrap.Modal(modalElement);
                    myModal.show();
                } catch (err) {
                    $(modalElement).modal('show');
                }
            }
        } else {
            console.error("Image source not found!");
        }
    });
})();

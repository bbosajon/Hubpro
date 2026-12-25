"use strict";

(function () {
    if (window.brandOffcanvasBound) {
        return;
    }
    window.brandOffcanvasBound = true;

    const EDIT_HOST = '#brand-edit-host';
    const VIEW_PANEL = '#brandViewOffcanvas';
    const DELETE_MODAL = '#brandDeleteModal';
    const SELECT_MODAL = '#select-brand-modal';
    let isLoadingEditForm = false;
    let isEditOpenedFromView = false;

    function showDetail($panel, name, value) {
        $panel.find('[data-detail="' + name + '"]').text(value ?? '');
    }

    function toggleDetail($panel, name, isVisible) {
        $panel.find('[data-detail="' + name + '"]').toggleClass('d-none', !isVisible);
    }

    function fillRowDetail($panel, name, value) {
        const hasValue = Boolean(value);
        showDetail($panel, name, value);
        toggleDetail($panel, name + '-row', hasValue);
    }

    function fillOptionalText($panel, name, value) {
        const $element = $panel.find('[data-detail="' + name + '"]');
        $element.text(value || $element.attr('data-empty-text'));
    }

    function fillStatus($panel, data) {
        const prefix = (key) => $panel.attr(key) + ' ' + data.name + ' ' + $panel.attr('data-status-text');
        const $input = $panel.find('[data-detail="status-input"]');

        $panel.find('[data-detail="status-id"]').val(data.brandId);
        $input.prop('checked', data.status === '1');
        $input.attr('data-on-title', prefix('data-turn-on-text'));
        $input.attr('data-off-title', prefix('data-turn-off-text'));
    }

    function fillDetails(trigger) {
        const data = trigger.dataset;
        const $panel = $(VIEW_PANEL);

        $panel.find('[data-detail="image"]').attr('src', data.image);
        showDetail($panel, 'name', data.name);
        fillRowDetail($panel, 'product-count', Number(data.productCount) > 0 ? data.productCount : '');
        fillRowDetail($panel, 'alt-text', data.altText);
        fillRowDetail($panel, 'created-at', data.createdAt);
        fillRowDetail($panel, 'updated-at', data.updatedAt);
        fillOptionalText($panel, 'meta-title', data.metaTitle);
        fillOptionalText($panel, 'meta-description', data.metaDescription);

        const hasMetaImage = Boolean(data.metaImage);
        $panel.find('[data-detail="meta-image"]')
            .attr('src', hasMetaImage ? data.metaImage : '')
            .attr('alt', data.metaTitle || 'Meta Image')
            .toggleClass('d-none', !hasMetaImage);
        toggleDetail($panel, 'meta-image-empty', !hasMetaImage);

        fillStatus($panel, data);

        $panel.find('[data-detail="delete-button"]').attr('data-brand-proxy-target', 'brand-delete-button-' + data.brandId);
        $panel.find('[data-detail="edit-button"]').attr('data-brand-proxy-target', 'brand-edit-button-' + data.brandId);
    }

    function updateCounter(input) {
        const maxLength = input.getAttribute('data-maxlength');

        if (maxLength === null) {
            return;
        }

        if (input.value.length > maxLength) {
            input.value = input.value.substring(0, maxLength);
        }

        $(input).closest('.form-group').find('span.text-body-light').text(input.value.length + '/' + maxLength);
    }

    function initEditForm($host) {
        $host.find('input.form-control, textarea.form-control').each(function () {
            updateCounter(this);
        });

        $host.find('[data-bs-toggle="tooltip"]').each(function () {
            bootstrap.Tooltip.getOrCreateInstance(this, {trigger: 'hover focus'});
        });

        $host.find('.brand-edit-back-btn').toggleClass('d-none', !isEditOpenedFromView);

        if (typeof checkPreExistingImages === 'function') {
            checkPreExistingImages();
        }
    }

    function clearEditHost($host) {
        $host.find('[data-bs-toggle="tooltip"]').each(function () {
            bootstrap.Tooltip.getInstance(this)?.dispose();
        });
        $host.find('.offcanvas').each(function () {
            bootstrap.Offcanvas.getInstance(this)?.dispose();
        });
        $host.empty();
    }

    function loadEditForm(url) {
        if (isLoadingEditForm) {
            return;
        }

        const $host = $(EDIT_HOST);
        isLoadingEditForm = true;

        $.ajax({url: url, method: 'GET', dataType: 'html'})
            .done(function (html) {
                clearEditHost($host);
                $host.html(html);
                initEditForm($host);
                bootstrap.Offcanvas.getOrCreateInstance($host.find('.offcanvas')[0]).show();
            })
            .fail(function () {
                toastMagic.error($host.data('error-message'));
            })
            .always(function () {
                isLoadingEditForm = false;
                isEditOpenedFromView = false;
            });
    }

    function fillOtherBrandOptions(brandId) {
        const brands = $('#get-brands').data('brands').data.filter((brand) => brand.id !== parseInt(brandId));
        const $select = $('.brand-option').empty();

        brands.forEach(function (brand) {
            $select.append($('<option></option>').attr('value', brand.id).text(brand.name));
        });
    }

    $(document).on('click', '[data-brand-proxy-target]', function () {
        const panel = this.closest('.offcanvas');
        const target = document.getElementById($(this).attr('data-brand-proxy-target'));

        if (this.getAttribute('data-detail') === 'edit-button') {
            isEditOpenedFromView = true;
        }

        if (panel && target) {
            $(panel).one('hidden.bs.offcanvas', function () {
                target.click();
            });
        }
    });

    $(document).on('click', '.brand-view-trigger', function () {
        fillDetails(this);
    });

    $(document).on('click', '.brand-edit-trigger', function (event) {
        event.preventDefault();
        loadEditForm($(this).attr('href'));
    });

    $(document).on('hidden.bs.offcanvas', EDIT_HOST + ' .offcanvas', function () {
        clearEditHost($(EDIT_HOST));
    });

    $(document).on('show.bs.modal', DELETE_MODAL, function (event) {
        const trigger = event.relatedTarget || event.originalEvent?.relatedTarget;

        if (!trigger) {
            return;
        }

        this.dataset.brandId = trigger.dataset.brandId;
        this.dataset.productCount = trigger.dataset.productCount;
        this.dataset.text = trigger.dataset.text;
    });

    $(document).on('click', DELETE_MODAL + ' .delete-brand', function () {
        const modal = $(DELETE_MODAL)[0];
        const brandId = modal.dataset.brandId;

        fillOtherBrandOptions(brandId);
        $('.product-brand-update-form-submit input[name=id]').val(brandId);
        $('.brand-title-message').html(modal.dataset.text);

        if (Number(modal.dataset.productCount) > 0) {
            $(DELETE_MODAL).modal('hide');
            $(SELECT_MODAL).modal('show');
        } else {
            $('.product-brand-update-form-submit').submit();
        }
    });

    $(document).on('input', EDIT_HOST + ' input.form-control, ' + EDIT_HOST + ' textarea.form-control', function () {
        updateCounter(this);
    });

    $(document).on('click', EDIT_HOST + ' .nav--tab__next, ' + EDIT_HOST + ' .nav--tab__prev', function () {
        const $button = $(this);
        const $nav = $button.siblings('.nav--tab');
        const isRtl = $('html').attr('dir') === 'rtl';
        const direction = ($button.hasClass('nav--tab__next') ? 1 : -1) * (isRtl ? -1 : 1);

        $nav.animate({scrollLeft: $nav.scrollLeft() + direction * $nav.find('li').outerWidth(true)}, 300, function () {
            $(document).trigger('shown.bs.tab');
        });
    });

    $(document).on('click', EDIT_HOST + ' button[type="reset"]', function () {
        const $form = $(this).closest('form');

        setTimeout(function () {
            $form.find('input.form-control, textarea.form-control').each(function () {
                updateCounter(this);
            });
        }, 10);
    });
})();

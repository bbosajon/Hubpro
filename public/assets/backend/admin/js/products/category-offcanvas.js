"use strict";

(function () {
    if (window.categoryOffcanvasBound) {
        return;
    }
    window.categoryOffcanvasBound = true;

    const EDIT_HOST = '#category-edit-host';
    const DETAILS_PANEL = '#categoryDetailsOffcanvas';
    let isLoadingEditForm = false;

    function showDetail($panel, name, value) {
        $panel.find('[data-detail="' + name + '"]').text(value ?? '');
    }

    function toggleDetail($panel, name, isVisible) {
        $panel.find('[data-detail="' + name + '"]').toggleClass('d-none', !isVisible);
    }

    function fillDetails(trigger) {
        const data = trigger.dataset;
        const $panel = $(DETAILS_PANEL);

        showDetail($panel, 'id', data.categoryId);
        showDetail($panel, 'name', data.name);
        showDetail($panel, 'main-category', data.mainCategory);
        showDetail($panel, 'sub-category', data.subCategory);
        showDetail($panel, 'product-count', data.productCount);
        showDetail($panel, 'sub-category-count', data.subCategoryCount);
        showDetail($panel, 'sub-sub-category-count', data.subSubCategoryCount);
        showDetail($panel, 'priority', data.priority);
        showDetail($panel, 'created-at', data.createdAt);
        showDetail($panel, 'updated-at', data.updatedAt);

        const hasIcon = Boolean(data.icon);
        toggleDetail($panel, 'icon-wrapper', hasIcon);
        $panel.find('[data-detail="icon"]').attr('src', hasIcon ? data.icon : '');

        const metaTitle = data.metaTitle || '';
        const metaDescription = data.metaDescription || '';
        showDetail($panel, 'meta-title', metaTitle);
        showDetail($panel, 'meta-description', metaDescription);
        toggleDetail($panel, 'meta-title', metaTitle !== '');
        toggleDetail($panel, 'meta-description', metaDescription !== '');
        toggleDetail($panel, 'meta-empty', metaTitle === '' && metaDescription === '');

        const hasMetaImage = Boolean(data.metaImage);
        toggleDetail($panel, 'meta-image-wrapper', hasMetaImage);
        $panel.find('[data-detail="meta-image"]').attr('src', hasMetaImage ? data.metaImage : '');

        $panel.find('[data-detail="delete-button"]').attr('data-offcanvas-proxy-target', data.categoryId);
        $panel.find('[data-detail="edit-button"]').attr('data-offcanvas-proxy-target', 'category-edit-button-' + data.categoryId);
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
        window.initCustomSelect2($host);

        $host.find('input.form-control, textarea.form-control').each(function () {
            updateCounter(this);
        });

        $host.find('[data-bs-toggle="tooltip"]').each(function () {
            bootstrap.Tooltip.getOrCreateInstance(this, {trigger: 'hover focus'});
        });

        if (typeof checkPreExistingImages === 'function') {
            checkPreExistingImages();
        }
    }

    function clearEditHost($host) {
        $host.find('select.select2-hidden-accessible').each(function () {
            $(this).select2('destroy');
        });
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
            });
    }

    $(document).on('click', '.category-details-trigger', function () {
        fillDetails(this);
    });

    $(document).on('click', '.category-edit-trigger', function (event) {
        event.preventDefault();
        loadEditForm($(this).attr('href'));
    });

    $(document).on('hidden.bs.offcanvas', EDIT_HOST + ' .offcanvas', function () {
        clearEditHost($(EDIT_HOST));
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
            $form.find('select.custom-select').each(function () {
                const $select = $(this);
                $select.val($select.data('initialSelected') || []).trigger('change');
            });
            $form.find('input.form-control, textarea.form-control').each(function () {
                updateCounter(this);
            });
        }, 10);
    });
})();

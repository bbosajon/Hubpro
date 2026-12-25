"use strict";

let getYesWord = $('#message-yes-word').data('text');
let getCancelWord = $('#message-cancel-word').data('text');
let messageAreYouSureDeleteThis = $('#message-are-you-sure-delete-this').data('text');
let messageYouWillNotAbleRevertThis = $('#message-you-will-not-be-able-to-revert-this').data('text');

$('.attribute-delete-button').on('click', function () {
    let attributeId = $(this).attr("id");
    Swal.fire({
        title: messageAreYouSureDeleteThis,
        text: messageYouWillNotAbleRevertThis,
        showCancelButton: true,
        confirmButtonColor: '#1455AC',
        cancelButtonColor: '#d33',
        confirmButtonText: getYesWord,
        cancelButtonText: getCancelWord,
        icon: 'warning',
        reverseButtons: true
    }).then((result) => {
        if (result.value) {
            $.ajaxSetup({
                headers: {
                    'X-CSRF-TOKEN': $('meta[name="_token"]').attr('content')
                }
            });
            $.ajax({
                url: $('#route-admin-attribute-delete').data('url'),
                method: 'POST',
                data: {id: attributeId},
                success: function (response) {
                    toastMagic.success(response.message);
                    location.reload();
                },
                error: function (xhr) {
                    let response = xhr.responseJSON || {};
                    toastMagic.error(response.errors?.[0]?.message || response.message || $('#text-validate-translate').data('something-went-wrong'));
                }
            });
        }
    })
})

$('.delete-brand').on('click', function () {
    let brandId = $(this).attr("id");
    let brands =$('#get-brands').data('brands').data
    brands = brands.filter(brands =>brands.id !== parseInt(brandId));
    let selectDropdown = $('.brand-option').empty();
    brands.forEach(brand => {
        let option = $('<option></option>').attr('value', brand.id).text(brand.name);
        selectDropdown.append(option);
    });
    $('.product-brand-update-form-submit input[name=id]').val(brandId)
    $('.brand-title-message').html($(this).data('text'))
    if($(this).data('product-count') > 0){
        $('#deleteModal-'+brandId).modal('hide');
        $('#select-brand-modal').modal('show');
    }else{
        $('.product-brand-update-form-submit').submit();
    }
});

const CATEGORY_MOVE_TARGET_SEARCH_DELAY = 250;

function loadCategoryMoveTargets(excludedCategoryId) {
    let searchUrl = $('#get-categories').data('search-url');
    let $select = $('.category-option');

    if ($select.hasClass('select2-hidden-accessible')) {
        $select.select2('destroy');
    }

    $select.empty().select2({
        width: '100%',
        dropdownParent: $('#select-category-modal'),
        ajax: {
            url: searchUrl,
            dataType: 'json',
            delay: CATEGORY_MOVE_TARGET_SEARCH_DELAY,
            data: function (params) {
                return { searchValue: params.term || '', exclude_id: excludedCategoryId };
            },
            processResults: function (options) {
                return { results: Array.isArray(options) ? options : [] };
            }
        }
    });

    $.get(searchUrl, { exclude_id: excludedCategoryId }).done(function (options) {
        if (Array.isArray(options) && options.length > 0 && !$select.val()) {
            $select.append(new Option(options[0].text, options[0].id, true, true)).trigger('change');
        }
    });
}

$('.delete-category').on('click', function () {
    let categoryId = $(this).attr("id");
    Swal.fire({
        title: messageAreYouSureDeleteThis,
        text: messageYouWillNotAbleRevertThis,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#1455AC',
        cancelButtonColor: '#d33',
        confirmButtonText: getYesWord,
        cancelButtonText: getCancelWord,
        reverseButtons: true
    }).then((result) => {
        if (result.value) {
            loadCategoryMoveTargets(categoryId);
            $('.product-category-update-form-submit input[name=id]').val(categoryId)

            $('.category-title-message').html($(this).data('text'))
            if($(this).data('product-count') > 0){
                $('#select-category-modal').modal('show');
            }else{
                $('.product-category-update-form-submit').submit();
            }

        }
    })
});

$(document).on('click', '[data-offcanvas-proxy-target]', function () {
    let panel = this.closest('.offcanvas');
    let target = document.getElementById($(this).attr('data-offcanvas-proxy-target'));
    if (panel && target) {
        $(panel).one('hidden.bs.offcanvas', function () {
            target.click();
        });
    }
});

$('.action-get-sub-category-onchange').on('change', function () {
    $.ajaxSetup({
        headers: {
            'X-CSRF-TOKEN': $('meta[name="_token"]').attr('content')
        }
    });
    $.ajax({
        type: 'POST',
        url: $(this).data('route'),
        data: {
            id: $(this).val()
        },
        success: function (response) {
            $("#parent_id").html(response.html);
        }
    });
});


$(document).on('submit', '.admin-category-store', async function (event) {
    event.preventDefault();

    if (!await validateFormHelper($(this))) return false;

    $.ajaxSetup({
        headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content') }
    });

    const formData = new FormData(this);
    $.ajax({
        url: $(this).attr('action'),
        type: $(this).attr('method') || 'POST',
        data: formData,
        processData: false,
        contentType: false,
        beforeSend: function () {
        },
        success: function (response) {
            ajaxResponseManager(response);
        },
        error: function (xhr) {
            xhrResponseManager(xhr);
        },
        complete: function () {
            formSubmitCleanup($(this));
        }
    });
});


$(document).ready(function() {
    $('.brand-edit-btn').on('click', function() {
        $('.brand-edit-back-btn').removeClass('d-none');
    });
});

document.addEventListener("DOMContentLoaded", function () {
    document.querySelectorAll(".offcanvas").forEach(function (canvas) {
        canvas.addEventListener("hidden.bs.offcanvas", function () {
            canvas.querySelector(".brand-edit-back-btn")?.classList.add("d-none");
        });
    });
});

"use strict";

$('.default-language-delete-alert').on('click', function () {
    let messageContainer = $('#get-language-warning-message');
    toastMagic.warning(messageContainer.data('title'), messageContainer.data('message'));
})

$('.mark-as-default-language-alert').on('click', function () {
    let messageContainer = $('#get-mark-default-warning-message');
    toastMagic.warning(messageContainer.data('title'), messageContainer.data('message'));
})

$('.default-currency-delete-alert').on('click', function () {
    let messageContainer = $('#get-currency-warning-message');
    toastMagic.warning(messageContainer.data('title'), messageContainer.data('message'));
})

$('.mark-as-default-currency').on('click', function () {
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content"),
        },
    });
    $.ajax({
        url: $('.mark-as-default-currency').data('ajax'),
        method: 'POST',
        data: {
            _token: $('meta[name="_token"]').attr("content"),
            code: $(this).data('code'),
        },
        success: function (response) {
            if (response?.mode?.toString() === 'multi_currency') {
                $('#defaultCurrencyChangeModal').find('.modal-body').html(response?.view);
                $('#defaultCurrencyChangeModal').modal('show');
            } else {
                toastMagic.success(response.message);
                setTimeout(() => {
                    location.reload();
                }, 2000)
            }
        },
        error: function (response) {
            if (response.status === 422) {
                let errors = response?.responseJSON?.errors;
                Object.keys(errors).forEach(function (key) {
                    toastMagic.error(errors[key][0]);
                });
            } else {
                toastMagic.error(response?.responseJSON?.message || 'Something went wrong!');
            }
        }
    });
});

$('.clean-database-form').on('submit', function (event) {
    const checkboxes = $(this).find('input[name="tables[]"]:checked');
    if (checkboxes.length === 0) {
        event.preventDefault();
        let cleanDatabaseFormMsg = $('.clean-database-form-msg');
        toastMagic.warning(cleanDatabaseFormMsg?.data('warning'), cleanDatabaseFormMsg?.data('warning-msg'), true);
    }
});


const SOFTWARE_UPDATE_RELOAD_DELAY = 5000;

function isSoftwareUpdateInterrupted(xhr) {
    return xhr?.status === 0 || xhr?.status >= 500;
}

function softwareUpdateErrorMessage(xhr, fallback) {
    const payload = xhr?.responseJSON;

    if (Array.isArray(payload?.errors) && payload.errors.length) {
        return payload.errors[0].message;
    }

    return payload?.message || fallback;
}

$('#software-update-form').on('submit', function (event) {
    event.preventDefault();
    const $form = $(this);
    const fallbackMessage = $form.data('request-failed');
    if ($('[name="update_file"]').val()) {
        $.ajaxSetup({
            headers: {
                'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
            }
        });
        let redirectRoute = $(this).data('redirect-route');
        let isReloadPending = false;
        let formData = new FormData(document.getElementById('software-update-form'));
        $.ajax({
            type: 'POST',
            url: $(this).attr('action'),
            data: formData,
            processData: false,
            contentType: false,
            xhr: function () {
                let xhr = new window.XMLHttpRequest();
                $('.progress-bar-container').show();
                xhr.upload.addEventListener("progress", function (e) {
                    if (e.lengthComputable) {
                        let percentage = Math.round((e.loaded * 100) / e.total);
                        $(".upload-progress-label").text(percentage + "%");
                        $('.upload-progress-bar').css('width', percentage + '%');
                    }
                }, false);
                return xhr;
            },
            beforeSend: function () {
                $form.find('[type="reset"], [type="submit"]').prop('disabled', true);
            },
            success: function (response) {
                if (response?.status) {
                    toastMagic.success(response?.message);
                    location.href = response?.redirect || redirectRoute;
                } else {
                    $('.progress-bar-container').hide();
                    toastMagic.error(response?.message || fallbackMessage);
                }
            },
            complete: function () {
                if (! isReloadPending) {
                    $form.find('[type="reset"], [type="submit"]').prop('disabled', false);
                }
            },
            error: function (xhr) {
                if (isSoftwareUpdateInterrupted(xhr)) {
                    isReloadPending = true;
                    toastMagic.info($form.data('update-in-progress'));
                    setTimeout(function () {
                        location.reload();
                    }, SOFTWARE_UPDATE_RELOAD_DELAY);
                    return;
                }

                $('.progress-bar-container').hide();
                toastMagic.error(softwareUpdateErrorMessage(xhr, fallbackMessage));
            },
        });
    } else {
        toastMagic.error($form.data('input-warning'));
    }
});

function pollSyncLanguagesProgress(el) {
    $.ajax({
        url: el.data("progress-route"),
        method: "GET",
        success: function (progress) {
            if (progress.status === "failed") {
                $("#syncing-languages-modal").modal("hide");
                toastMagic.error(progress.message);
                return;
            }

            if (progress.status === "idle") {
                $("#syncing-languages-modal").modal("hide");
                toastMagic.error(el.data("stalled-text"));
                return;
            }

            if (progress.status === "done") {
                toastMagic.success(progress.message);
                setTimeout(() => location.reload(), 800);
                return;
            }

            setTimeout(() => pollSyncLanguagesProgress(el), 3000);
        },
        error: function () {
            $("#syncing-languages-modal").modal("hide");
        },
    });
}

$("#sync-languages-confirm").on("click", function () {
    let el = $("#get-sync-languages-route-and-text");

    $("#sync-languages-modal").modal("hide");
    $("#syncing-languages-modal").modal("show");

    $.ajaxSetup({
        headers: { "X-CSRF-TOKEN": $('meta[name="_token"]').attr("content") },
    });

    $.ajax({
        url: el.data("route"),
        method: "POST",
        success: function () {
            pollSyncLanguagesProgress(el);
        },
        error: function () {
            $("#syncing-languages-modal").modal("hide");
        },
    });
});

$(document).ajaxComplete(function (event, xhr, settings) {
    if (!settings.url || settings.url.indexOf('language/update-status') === -1) {
        return;
    }

    let switchers = $('.language-setup-table tbody .switcher_input');
    let active = switchers.filter(':checked').length;

    $('#language-metric-cards [data-metric="active"]').text(active);
    $('#language-metric-cards [data-metric="inactive"]').text(Math.max(0, switchers.length - active));
});

function applyChosenLanguage(option) {
    let direction = option.data('direction') === 'rtl' ? 'rtl' : 'ltr';

    $('#add-language-name').val(option.data('name') || '');
    $('#add-direction-left').prop('checked', direction === 'ltr');
    $('#add-direction-right').prop('checked', direction === 'rtl');
}

$('#add-language-code').on('change', function () {
    applyChosenLanguage($(this).find('option:selected'));
});

$('#add-language-code').closest('form').on('reset', function () {
    setTimeout(function () {
        $('#add-language-code').val(null).trigger('change');
    });
});

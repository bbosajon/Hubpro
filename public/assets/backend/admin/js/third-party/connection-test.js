"use strict";

const connectionTestTones = {success: 'success', warning: 'warning', error: 'danger'};
const connectionTestIcons = {success: 'fi-sr-check-circle', warning: 'fi-sr-exclamation', error: 'fi-sr-triangle-warning'};
const connectionTestStateTones = {passed: 'success', failed: 'danger', warning: 'warning', not_checked: 'secondary'};
const connectionTestProbeTimeout = 10000;

function setConnectionTestBusy($button, isBusy) {
    const $label = $button.find('.connection-test-label');

    if (isBusy) {
        $button.data('idle-text', $label.text());
        $label.text($button.data('testing-text'));
    } else if ($button.data('idle-text')) {
        $label.text($button.data('idle-text'));
    }

    $button.prop('disabled', isBusy).attr('aria-busy', isBusy ? 'true' : 'false');
    $button.find('.connection-test-spinner').toggleClass('d-none', !isBusy);
    $button.find('.connection-test-icon').toggleClass('d-none', isBusy);
}

function renderConnectionTestResult($result, status, message, checks) {
    const tone = connectionTestTones[status] || 'danger';
    const icon = connectionTestIcons[status] || connectionTestIcons.error;
    const $note = $('<div>', {class: `bg-${tone} bg-opacity-10 fs-12 px-12 py-10 text-dark rounded`});

    $note.append(
        $('<div>', {class: 'd-flex gap-2 align-items-center fw-semibold'}).append(
            $('<i>', {class: `fi ${icon} text-${tone} d-flex`}),
            $('<span>').text(message)
        )
    );

    if (checks.length) {
        const $list = $('<ul>', {class: 'list-unstyled mb-0 mt-2 d-flex flex-column gap-2'});

        checks.forEach(function (check) {
            $list.append(
                $('<li>', {class: 'd-flex justify-content-between align-items-center gap-3'}).append(
                    $('<span>').text(check.label),
                    $('<span>', {class: `badge badge-soft-${connectionTestStateTones[check.state] || 'secondary'} fs-10 text-nowrap`}).text(check.state_label)
                )
            );
        });

        $note.append($list);
    }

    $result.empty().append($note).removeClass('d-none');
}

function runConnectionBrowserProbe(probeUrl, kind, key) {
    return new Promise(function (resolve) {
        const nonce = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
        const iframe = document.createElement('iframe');
        let isSettled = false;

        const settle = function (outcome) {
            if (isSettled) {
                return;
            }

            isSettled = true;
            window.removeEventListener('message', onMessage);
            iframe.remove();
            resolve(outcome);
        };

        const onMessage = function (event) {
            if (event.origin === window.location.origin && event.source === iframe.contentWindow && event.data && event.data.connectionProbe === nonce) {
                settle({ok: event.data.ok === true, token: event.data.token || ''});
            }
        };

        window.addEventListener('message', onMessage);
        iframe.setAttribute('aria-hidden', 'true');
        iframe.setAttribute('tabindex', '-1');
        iframe.style.cssText = 'position:absolute;width:1px;height:1px;left:-9999px;border:0;';
        iframe.src = `${probeUrl}#${new URLSearchParams({kind: kind, key: key, nonce: nonce}).toString()}`;
        document.body.appendChild(iframe);
        setTimeout(function () {
            settle({ok: false, token: ''});
        }, connectionTestProbeTimeout);
    });
}

function renderBrowserOnlyProbeResult($button, $result, outcome) {
    const checkState = outcome.ok ? 'passed' : 'failed';

    renderConnectionTestResult(
        $result,
        outcome.ok ? 'success' : 'error',
        $button.data(outcome.ok ? 'probe-success-text' : 'probe-failure-text'),
        [{label: $button.data('probe-check-label'), state: checkState, state_label: $button.data(`${checkState}-text`)}]
    );
}

function connectionTestInvalidFieldName(xhr) {
    const errors = xhr?.responseJSON?.errors;
    let field = '';

    if (Array.isArray(errors)) {
        field = errors[0]?.error_code || '';
    } else if (errors && typeof errors === 'object') {
        field = Object.keys(errors)[0] || '';
    }

    return field.split('.').map((part, index) => index === 0 ? part : `[${part}]`).join('');
}

function markConnectionTestInvalidField($form, xhr) {
    const fieldName = xhr.status === 422 ? connectionTestInvalidFieldName(xhr) : '';

    if (fieldName === '') {
        return;
    }

    const $field = $form.find('[name]').filter(function () {
        return this.name === fieldName;
    }).first();

    if ($field.length === 0) {
        return;
    }

    $field.addClass('is-invalid connection-test-invalid').trigger('focus');
    $field.one('input change', function () {
        $field.removeClass('is-invalid connection-test-invalid');
    });
}

function sendConnectionTest($button, $result, formData) {
    $.ajax({
        url: $button.data('route'),
        type: 'POST',
        data: formData,
        processData: false,
        contentType: false,
        headers: {
            'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content'),
            'Accept': 'application/json'
        },
        success: function (response) {
            renderConnectionTestResult($result, response.status, response.message, response.checks || []);
        },
        error: function (xhr) {
            const messages = typeof getXhrErrorMessages === 'function' ? getXhrErrorMessages(xhr) : [];

            renderConnectionTestResult($result, 'error', messages[0] || $('#text-validate-translate').data('something-went-wrong'), []);
            markConnectionTestInvalidField($button.closest('form'), xhr);
        },
        complete: function () {
            setConnectionTestBusy($button, false);
        }
    });
}

$(document).on('click', '.connection-test-button', function () {
    const $button = $(this);

    if ($button.hasClass('call-demo-alert') || $button.prop('disabled')) {
        return;
    }

    const $form = $button.closest('form');
    const $result = $form.find('.connection-test-result').first();
    const formData = new FormData($form[0]);
    const probe = $button.data('browser-probe');

    formData.delete('_method');
    $form.find('input[type="file"]').each(function () {
        if (!this.files || this.files.length === 0) {
            formData.delete(this.name);
        }
    });

    setConnectionTestBusy($button, true);
    $form.find('.connection-test-invalid').removeClass('is-invalid connection-test-invalid');
    $result.addClass('d-none').empty();

    if (!probe) {
        sendConnectionTest($button, $result, formData);

        return;
    }

    const key = String($form.find(`[name="${$button.data('probe-key-field')}"]`).val() || '').trim();

    if (key === '') {
        renderConnectionTestResult($result, 'error', $button.data('probe-missing-key-text'), []);
        setConnectionTestBusy($button, false);

        return;
    }

    runConnectionBrowserProbe($button.data('probe-url'), probe, key).then(function (outcome) {
        if (!$button.data('route')) {
            renderBrowserOnlyProbeResult($button, $result, outcome);
            setConnectionTestBusy($button, false);

            return;
        }

        formData.append('browser_probe_status', outcome.ok ? 'passed' : 'failed');
        formData.append('browser_probe_token', outcome.token);
        sendConnectionTest($button, $result, formData);
    });
});

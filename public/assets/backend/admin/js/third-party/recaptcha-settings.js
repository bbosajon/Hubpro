"use strict";

$('#recaptcha-status-form').on('submit', function (event) {
    const form = this;
    const $form = $(form);
    const $probeButton = $form.find('.connection-test-button[data-browser-probe="recaptcha"]').first();
    const siteKey = String($form.find('[name="site_key"]').val() || '').trim();

    if (event.isDefaultPrevented() || $form.data('recaptcha-probe-finished')) {
        return;
    }

    if (!$form.find('[name="status"]').is(':checked') || siteKey === '' || $probeButton.length === 0 || typeof runConnectionBrowserProbe !== 'function') {
        return;
    }

    event.preventDefault();
    $form.find('[type="submit"]').attr('disabled', true);

    runConnectionBrowserProbe($probeButton.data('probe-url'), 'recaptcha', siteKey).then(function (outcome) {
        $form.find('[name="browser_probe_status"], [name="browser_probe_token"]').remove();
        $('<input>', {type: 'hidden', name: 'browser_probe_status', value: outcome.ok ? 'passed' : 'failed'}).appendTo($form);
        $('<input>', {type: 'hidden', name: 'browser_probe_token', value: outcome.token || ''}).appendTo($form);
        $form.data('recaptcha-probe-finished', true);
        form.submit();
    });
});

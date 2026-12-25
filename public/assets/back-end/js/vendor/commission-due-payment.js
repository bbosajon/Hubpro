'use strict';

(function () {
    function showOfflineFields($form, isOffline) {
        const methodId = isOffline ? String($form.find('.js-commission-due-offline-method:checked').val() ?? '') : '';

        $form.find('.js-commission-due-offline-fields').each(function () {
            const isSelected = methodId !== '' && String($(this).data('method-id')) === methodId;
            $(this).toggleClass('d-none', !isSelected);
            $(this).find('input, textarea').each(function () {
                $(this).prop('disabled', !isSelected).prop('required', isSelected && Number($(this).data('required')) === 1);
            });
        });
    }

    function refreshPaymentForm($form) {
        const paymentMethod = $form.find('input[name="payment_method"]:checked').val();
        const isOffline = paymentMethod === 'offline_payment';
        const isBalance = paymentMethod === 'wallet';
        const hasOfflineMethod = $form.find('.js-commission-due-offline-method:checked').length > 0;
        const $submit = $form.find('.js-commission-due-submit');

        $form.find('.js-commission-due-offline-section').toggleClass('d-none', !isOffline);
        $form.find('.js-commission-due-offline-method').prop('disabled', !isOffline).prop('required', isOffline);
        showOfflineFields($form, isOffline);
        $submit.text(isOffline ? $submit.data('offline-label') : (isBalance ? $submit.data('balance-label') : $submit.data('digital-label')));
        $submit.prop('disabled', !paymentMethod || (isOffline && !hasOfflineMethod));

        $form.find('.js-commission-due-option').each(function () {
            $(this).toggleClass(String($(this).data('selected-class')), $(this).closest('label').find('input').is(':checked'));
        });
    }

    $(document).on('change', '.js-commission-due-payment-form input[name="payment_method"], .js-commission-due-offline-method', function () {
        refreshPaymentForm($(this).closest('form'));
    });

    $(document).on('click', '.js-commission-due-payment-form [data-unsupported-message]', function (event) {
        event.preventDefault();
        toastMagic.warning($(this).data('unsupported-message'));
    });

    $(document).on('submit', '.js-commission-due-payment-form', function () {
        const $submit = $(this).find('.js-commission-due-submit');
        const isGateway = !['wallet', 'offline_payment'].includes(String($(this).find('input[name="payment_method"]:checked').val() ?? ''));
        $submit.prop('disabled', true);
        if (isGateway) {
            $submit.text($submit.data('loading-label'));
        }
    });
})();

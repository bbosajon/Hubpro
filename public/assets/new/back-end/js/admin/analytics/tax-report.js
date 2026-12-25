'use strict';

$(document).ready(function () {
    const form = $('[data-tax-report-form]');

    function toggleCustomDates() {
        const isCustom = form.find('[data-tax-date-range]').val() === 'custom';
        form.find('[data-tax-custom-dates]').toggleClass('d-none', !isCustom);
    }

    function toggleCalculateTargets() {
        const calculateOn = form.find('[data-tax-calculate]').val();
        form.find('[data-tax-calculate-target]').each(function () {
            $(this).toggleClass('d-none', $(this).data('tax-calculate-target') !== calculateOn);
        });
    }

    function isDateOrderInvalid() {
        const from = form.find('[data-tax-date-from]').val();
        const to = form.find('[data-tax-date-to]').val();
        const isCustom = form.find('[data-tax-date-range]').val() === 'custom';

        return isCustom && from !== '' && to !== '' && to < from;
    }

    function toggleDateOrderError() {
        form.find('[data-tax-date-error]').toggleClass('d-none', !isDateOrderInvalid());
    }

    form.on('change', '[data-tax-date-range]', toggleCustomDates);
    form.on('change', '[data-tax-calculate]', toggleCalculateTargets);
    form.on('change', '[data-tax-date-range], [data-tax-date-from], [data-tax-date-to]', toggleDateOrderError);
    form.on('submit', function (event) {
        if (isDateOrderInvalid()) {
            event.preventDefault();
            form.find('[data-tax-date-error]').removeClass('d-none');
        }
    });

    $(document).on('click', '[data-tax-breakdown-toggle]', function () {
        $('#' + $(this).data('tax-breakdown-toggle')).toggleClass('d-none');
    });

    $(document).on('input', '[data-tax-search]', function () {
        const term = $(this).val().toString().trim().toLowerCase();
        $('[data-tax-row]').each(function () {
            const matches = term === '' || $(this).text().toLowerCase().includes(term);
            $(this).toggleClass('d-none', !matches);
            if (!matches) {
                $(this).next('.bo-tax-breakdown').addClass('d-none');
            }
        });
    });
});

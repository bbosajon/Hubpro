"use strict";

function updateCartQuantityList(minimumOrderQuantity, key, increment, event) {
    let input = $('#cart_quantity_web' + key);
    let quantity = parseInt(input.val()) + parseInt(increment);

    if (input.val() > input.data('current-stock') && event === 'minus') {
        removeProductFromCartList(key);
        return;
    }

    if (minimumOrderQuantity > quantity && event !== 'delete') {
        showCartQuantityHint(input);
        $('.cartQuantity' + key).val(minimumOrderQuantity);
        return;
    }

    clearCartQuantityHint(input);

    if (input.val() == input.data('min') && event === 'delete') {
        removeProductFromCartList(key);
        return;
    }

    $('.cartQuantity' + key).val(quantity);
    cartQuantityStepperState();

    $.post($('#route-cart-updateQuantity').data('url'), {
        _token: $('meta[name="_token"]').attr('content'),
        key,
        quantity
    }, function (response) {
        if (response.status == 0) {
            showCartQuantityHint(input, response.message);
            $('.cartQuantity' + key).val(response['qty']);
            cartQuantityStepperState();
            return;
        }
        refreshCartSummary(response);
    });
}

function removeProductFromCartList(key) {
    $.post($('#route-cart-remove').data('url'), {
            _token: $('meta[name="_token"]').attr('content'),
            key: key
        },
        function (response) {
            let segmentArray = window.location.pathname.split('/');
            let segment = segmentArray[segmentArray.length - 1];
            if (segment === 'checkout-payment' || segment === 'checkout-details') {
                location.reload();
                return;
            }
            refreshCartSummary(response.data);
        });
}

function refreshCartSummary(html) {
    $('#cart-summary').empty().html(html);
    $('body > .tooltip').remove();
    $('[data-toggle="tooltip"]').tooltip();
    cartListQuantityUpdateInit();
    actionCheckoutFunctionInit();
    cartPageControlsInit();
    couponCode();
    updateNavCart();
}

function showCartQuantityHint(input, message) {
    let hint = input.closest('.sc-item__qty').find('.sc-qty-hint');
    hint.text(message || hint.data('minimum-order-message')).addClass('is-shown');
}

function clearCartQuantityHint(input) {
    input.closest('.sc-item__qty').find('.sc-qty-hint').removeClass('is-shown').text('');
}

function cartPageControlsInit() {
    $('.sc-page .action-remove-cart-item').off('click.cartPage').on('click.cartPage', function () {
        removeProductFromCartList($(this).data('cart-id'));
    });

    $('#sc-select-all').off('change.cartPage').on('change.cartPage', function () {
        let selectAll = this.checked;
        $('.sc-page .shop-item-check:not(:disabled), .sc-page .shop-head-check:not(:disabled)').prop('checked', selectAll);
        $('.sc-page .shop-head-check-desktop').first().trigger('change');
    });

    $('.sc-page .shop-item-check, .sc-page .shop-head-check')
        .off('change.cartPage').on('change.cartPage', cartSelectAllState);

    cartSelectAllState();
    cartQuantityStepperState();
}

function cartSelectAllState() {
    let items = $('.sc-page .shop-item-check:not(:disabled)');
    let checked = items.filter(':checked').length;

    $('#sc-select-all')
        .prop('checked', items.length > 0 && checked === items.length)
        .prop('indeterminate', checked > 0 && checked < items.length);
}

function cartQuantityStepperState() {
    $('.sc-page .qty_input').each(function () {
        let input = $(this);
        let quantity = parseInt(input.val());
        let minimum = parseInt(input.data('minimum-order')) || 1;
        let stock = parseInt(input.data('current-stock'));

        if (input.prop('disabled')) {
            return;
        }
        input.siblings('.qty_minus').prop('disabled', !isNaN(quantity) && quantity <= minimum);
        input.siblings('.qty_plus').prop('disabled', !isNaN(quantity) && !isNaN(stock) && quantity >= stock);
    });
}

function setShippingId(id, cartGroupId) {
    if (!id) {
        return;
    }

    $.get({
        url: $('#route-customer-set-shipping-method').data('url'),
        dataType: 'json',
        data: {
            id: id,
            cart_group_id: cartGroupId
        },
        beforeSend: function () {
            $('#loading').show();
        },
        success: function () {
            location.reload();
        },
        complete: function () {
            $('#loading').hide();
        },
    });
}

function handleBlockedCheckout(messages) {
    let notes = $('.sc-page .sc-checkout-note');

    if (messages && messages.length) {
        notes.find('.sc-checkout-note__list').empty().append(
            messages.map(function (message) {
                return $('<li></li>').text(message);
            })
        );
        notes.prop('hidden', false);
    }

    flagUnresolvedShippingChoices();
}

function flagUnresolvedShippingChoices() {
    let pending = $('.sc-page .sc-ship--pending');

    $('.sc-page .sc-shop, .sc-page .sc-panel').removeClass('is-flagged');
    pending.closest('.sc-shop, .sc-panel').addClass('is-flagged');

    let target = pending.first().closest('.sc-shop, .sc-panel').get(0)
        || $('.sc-page .sc-note--attention, .sc-page .sc-note--danger').first().closest('.sc-shop').get(0)
        || $('.sc-page .sc-checkout-note:visible').get(0);

    if (target) {
        target.scrollIntoView({behavior: 'smooth', block: 'center'});
    }
}

$(function () {
    cartPageControlsInit();

    if ($('#cart-summary').data('flag-blockers')) {
        flagUnresolvedShippingChoices();
    }
});

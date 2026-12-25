$(document).ready(function () {
    function getAuctionAiMessage(key) {
        return $('#message-auction-ai-' + key).data('text');
    }

    function showErrorToast(message) {
        if (typeof toastMagic !== 'undefined' && typeof toastMagic.error === 'function') {
            toastMagic.error(message);
        }
    }

    function getAuctionDescription(lang) {
        if (!lang) {
            return '';
        }

        const editorElement = document.getElementById('description-' + lang + '-editor');
        const textareaValue = $('#description-' + lang).val() || '';

        if (!editorElement) {
            return textareaValue;
        }

        const quillEditor = $(editorElement).data('quill') || Quill.find(editorElement);
        return quillEditor ? quillEditor.root.innerHTML : textareaValue;
    }

    function toggleGeneratingState($button, isGenerating) {
        const $aiText = $button.find('.ai-text-animation');
        const $buttonText = $button.find('.btn-text');

        $button.prop('disabled', isGenerating);

        if (isGenerating) {
            $buttonText.text('');
            $aiText.removeClass('d-none').addClass('ai-text-animation-visible');
            return;
        }

        $buttonText.text(getAuctionAiMessage('regenerate'));
        $aiText.addClass('d-none').removeClass('ai-text-animation-visible');
    }

    function showAuctionAiError(xhr, fallbackMessage) {
        const messages = [];

        const collect = function (value) {
            if (value == null) {
                return;
            }
            if (Array.isArray(value)) {
                value.forEach(collect);
                return;
            }
            if (typeof value === 'object') {
                if (typeof value.message === 'string') {
                    messages.push(value.message);
                    return;
                }
                Object.values(value).forEach(collect);
                return;
            }
            messages.push(String(value));
        };

        if (xhr && xhr.responseJSON && xhr.responseJSON.errors) {
            collect(xhr.responseJSON.errors);
        }

        if (!messages.length && xhr && xhr.responseJSON && xhr.responseJSON.message) {
            messages.push(xhr.responseJSON.message);
        }

        if (!messages.length) {
            messages.push(fallbackMessage);
        }

        messages.forEach(showErrorToast);
    }

    function updateAiRemainingCount(response) {
        const remaining = response?.data?.remaining_count;

        if (typeof remaining === "number") {
            $("#ai-remaining-count").find("#count").text(remaining);
        }
    }

    $(document).on('click', '.auction-general-setup-generate', function () {
        const $button = $(this);
        let stepSucceeded = false;
        const route = $button.data('route');
        const $container = $('.auction-general-setup-section').first();
        const lang = $button.data('lang');
        const title = ($('#' + lang + '_name').val() || '').trim();
        const description = getAuctionDescription(lang);

        if (!title.length) {
            showErrorToast(getAuctionAiMessage('general-setup-name-required'));
            return;
        }

        $container.addClass('outline-animating');
        toggleGeneratingState($button, true);

        $.ajax({
            url: route,
            type: 'POST',
            headers: { 'X-CSRF-TOKEN': $('meta[name="_token"]').attr('content') },
            dataType: 'json',
            data: {
                name: title,
                description: description,
                langCode: lang
            },
            success: function (response) {
                updateAiRemainingCount(response);
                const data = response?.data?.data;

                if (!data || typeof data !== 'object') {
                    showErrorToast(getAuctionAiMessage('general-setup-failed'));
                    return;
                }

                if (data.product_type) {
                    $('#product_type').val(data.product_type).trigger('change');
                }

                if (data.category_id) {
                    $('#category_id').val(data.category_id).trigger('change');
                }

                if (Object.prototype.hasOwnProperty.call(data, 'brand_id')) {
                    $('#brand_id').val(data.brand_id || '').trigger('change');
                }

                if (Object.prototype.hasOwnProperty.call(data, 'item_condition')) {
                    $('#item_condition').val(data.item_condition || '').trigger('input');
                }

                stepSucceeded = true;
            },
            error: function (xhr) {
                showAuctionAiError(xhr, getAuctionAiMessage('general-setup-error'));
            },
            complete: function () {
                setTimeout(function () {
                    $container.removeClass('outline-animating');
                }, 500);

                toggleGeneratingState($button, false);
                $(document).trigger('auction-ai-step-complete', [{ step: 'general-setup', success: stepSucceeded }]);
            }
        });
    });
});

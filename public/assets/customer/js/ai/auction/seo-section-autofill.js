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
            return { html: '', plain: '' };
        }

        const editorElement = document.getElementById('description-' + lang + '-editor');
        const textareaValue = $('#description-' + lang).val() || '';

        if (!editorElement) {
            const plainText = textareaValue.replace(/<[^>]+>/g, ' ').trim();
            return { html: textareaValue, plain: plainText };
        }

        const quillEditor = $(editorElement).data('quill') || Quill.find(editorElement);
        if (!quillEditor) {
            const plainText = textareaValue.replace(/<[^>]+>/g, ' ').trim();
            return { html: textareaValue, plain: plainText };
        }

        return {
            html: quillEditor.root.innerHTML,
            plain: quillEditor.getText().trim()
        };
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

    $(document).on('click', '.auction-seo-generate', function () {
        const $button = $(this);
        let stepSucceeded = false;
        const route = $button.data('route');
        const $container = $('.seo_wrapper').find('.outline-wrapper').first();
        const lang = $button.data('lang');
        const title = ($('#' + lang + '_name').val() || '').trim();
        const description = getAuctionDescription(lang);

        if (!title.length) {
            showErrorToast(getAuctionAiMessage('seo-name-required'));
            return;
        }

        if (!description.plain.length) {
            showErrorToast(getAuctionAiMessage('seo-description-required'));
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
                description: description.html,
                langCode: lang
            },
            success: function (response) {
                updateAiRemainingCount(response);
                const data = response?.data?.data;

                if (!data || typeof data !== 'object') {
                    showErrorToast(getAuctionAiMessage('seo-failed'));
                    return;
                }

                $('#meta_title').val(data.meta_title || '').trigger('input');
                $('#meta_description').val(data.meta_description || '').trigger('input');

                if (data.meta_index) {
                    $('input[name="meta_index"][value="' + data.meta_index + '"]').prop('checked', true);
                }

                $('input[name="meta_no_follow"]').prop('checked', data.meta_no_follow == 1);
                $('input[name="meta_no_image_index"]').prop('checked', data.meta_no_image_index == 1);
                $('input[name="meta_no_archive"]').prop('checked', data.meta_no_archive == 1);
                $('input[name="meta_no_snippet"]').prop('checked', data.meta_no_snippet == 1);
                $('input[name="meta_max_snippet"]').prop('checked', data.meta_max_snippet == 1);
                $('input[name="meta_max_video_preview"]').prop('checked', data.meta_max_video_preview == 1);
                $('input[name="meta_max_image_preview"]').prop('checked', data.meta_max_image_preview == 1);

                $('input[name="meta_max_snippet_value"]').val(data.meta_max_snippet_value ?? -1).trigger('input');
                $('input[name="meta_max_video_preview_value"]').val(data.meta_max_video_preview_value ?? -1).trigger('input');

                if (Object.prototype.hasOwnProperty.call(data, 'meta_max_image_preview_value')) {
                    $('select[name="meta_max_image_preview_value"]').val(data.meta_max_image_preview_value || 'large').trigger('change');
                }

                stepSucceeded = true;
            },
            error: function (xhr) {
                showAuctionAiError(xhr, getAuctionAiMessage('seo-error'));
            },
            complete: function () {
                setTimeout(function () {
                    $container.removeClass('outline-animating');
                }, 500);

                toggleGeneratingState($button, false);
                $(document).trigger('auction-ai-step-complete', [{ step: 'seo-section', success: stepSucceeded }]);
            }
        });
    });
});

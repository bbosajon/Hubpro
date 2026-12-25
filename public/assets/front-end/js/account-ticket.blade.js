"use strict";

$(document).ready(function() {
    $('.delete-ticket-by-modal').on('click', function (){
        let link = $(this).data('link');
        $('#delete-ticket-form').attr('action', link);
        $('#delete-ticket-modal').modal('show');
    });

    $('#ticket-subject, #ticket-priority, #ticket-description').on('input change', toggleTicketSubmitButton);
    $('#ticket-description').on('input', showTicketDescriptionLength);

    const stickyElement = $('.bottom-sticky_ele');
    const offsetElement = $('.bottom-sticky_offset');

    if(stickyElement.length !== 0){
        $(window).on('scroll', function() {
            const elementOffset = offsetElement.offset().top;
            const scrollTop = $(window).scrollTop();
            if (scrollTop >= elementOffset) {
                stickyElement.addClass('stick');
            } else {
                stickyElement.removeClass('stick');
            }
        });
    }
});

let reviewTicketSelectedFiles = [];

function showTicketDescriptionLength() {
    $('#ticket-description-count').text($('#ticket-description').val().length);
}

function toggleTicketSubmitButton() {
    const hasSubject = $.trim($('#ticket-subject').val()) !== '';
    const hasPriority = !!$('#ticket-priority').val();
    const hasDescription = $.trim($('#ticket-description').val()) !== '';
    const hasAttachment = reviewTicketSelectedFiles.length > 0;

    $('#ticket-submit-button').prop('disabled', !(hasSubject && hasPriority && (hasDescription || hasAttachment)));
}
$(document).on('ready', () => {
    $(".attachmentfiles").on('change', function () {
        for (let i = 0; i < this.files.length; ++i) {
            reviewTicketSelectedFiles.push(this.files[i]);
        }
        let pre_container = $(this).closest('.upload_images_area');
        displaySelectedFiles(pre_container);
        toggleTicketSubmitButton();
    });

    function displaySelectedFiles(pre_container = null) {
        let container;
        if(pre_container == null) {
            container = document.getElementsByClassName("selected-files-container");
        }else {
            container = pre_container.find('.selected-files-container');
        }
        container.innerHTML = "";
        reviewTicketSelectedFiles.forEach((file, index) => {
            const input = document.createElement("input");
            input.type = "file";
            input.name = `image[${index}]`;
            input.classList.add(`image_index${index}`);
            input.hidden = true;
            container.append(input);
            const blob = new Blob([file], { type: file.type });
            const file_obj = new File([file],file.name);
            const dataTransfer = new DataTransfer();
            dataTransfer.items.add(file_obj);
            input.files = dataTransfer.files;
        });

        pre_container.find(".filearray").empty();
        for (let i = 0; i < reviewTicketSelectedFiles.length; ++i) {
            let filereader = new FileReader();
            let uploadDiv = jQuery.parseHTML("<div class='upload_img_box mb-2'><span class='img-clear'><i class='tio-clear'></i></span><img src='' alt=''></div>");

            filereader.onload = function () {
                let imageData = this.result;
                $(uploadDiv).find('img').attr('src', imageData);
            };

            filereader.readAsDataURL(reviewTicketSelectedFiles[i]);
            pre_container.find(".filearray").append(uploadDiv);
            $(uploadDiv).find('.img-clear').on('click', function () {
                $(this).closest('.upload_img_box').remove();
                reviewTicketSelectedFiles.splice(i, 1);
                $('.image_index'+i).remove();
                toggleTicketSubmitButton();
            });
        }
    }
});

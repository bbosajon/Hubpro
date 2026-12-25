'use strict';
$(document).ready(function () {
    $('.vendor-registration-reason-update-view').on('click',function (){
        $.ajax({
            url: $(this).data('action'),
            type: 'GET',
            beforeSend: function () {
                $('#loading').fadeIn();
            },
            success: function(response) {

                $('.vendor-registration-reason-update-modal').html(response.view);
                $('#update-vendor-registration-reason-modal').modal('show');
            },
            complete: function () {
                $('#loading').fadeOut();
            }
        })
    })
    $(document).on('click', '.edit', function () {
        let route = $(this).attr("data-id");
        let editForm = $($(this).data('bs-target')).closest('form');
        $.ajax({
            url: route,
            type: "GET",
            data: {"_token": $('meta[name="_token"]').attr('content')},
            dataType: "json",
            success: function (data) {
                editForm.find('[name="question"]').val(data.question);
                editForm.find('[name="answer"]').val(data.answer);
                editForm.find('[name="ranking"]').val(data.ranking);
                $("#check-status").attr('checked',(data.status === 1));
                editForm.attr("action", route);
                $('#editModal').modal('show');
            }
        });
    });
});

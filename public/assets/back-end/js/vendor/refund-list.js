"use strict";

$(document)
    .off("show.bs.modal.refundList")
    .on("show.bs.modal.refundList", "#approveModal, #rejectModal", function (event) {
        const trigger = event.relatedTarget;
        if (!trigger || !trigger.dataset.refundId) {
            return;
        }
        const form = this.querySelector("form");
        form.reset();
        form.querySelector('input[name="id"]').value = trigger.dataset.refundId;
    });

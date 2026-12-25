"use strict";

(function () {
    if (window.refundListModalsBound) {
        return;
    }
    window.refundListModalsBound = true;

    const modalIds = ["approveModal", "rejectModal", "refundModal"];

    function fillRefundModal(modal, trigger) {
        const form = modal.querySelector("form");
        form.reset();
        form.querySelector('input[name="id"]').value = trigger.dataset.refundId;

        const submitButton = form.querySelector(".form-submit");
        $(submitButton)
            .data("redirect-route", trigger.dataset.redirectRoute)
            .attr("data-redirect-route", trigger.dataset.redirectRoute);

        const approvalNote = modal.querySelector("[data-approval-note]");
        if (approvalNote) {
            const alreadyApproved = trigger.dataset.refundStatus === "approved";
            approvalNote.classList.toggle("d-none", alreadyApproved);
            approvalNote.querySelector("textarea").disabled = alreadyApproved;
        }
    }

    document.addEventListener("show.bs.modal", function (event) {
        const modal = event.target;
        const trigger = event.relatedTarget;
        if (!trigger || !trigger.dataset.refundId || !modalIds.includes(modal.id)) {
            return;
        }
        fillRefundModal(modal, trigger);
    });
})();

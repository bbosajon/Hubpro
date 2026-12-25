"use strict";

(function () {
    if (window.adminReviewModalBound) {
        return;
    }
    window.adminReviewModalBound = true;

    const MODAL_ID = "review-view-modal";
    const TEXT_LIMIT = 298;

    function field(modal, name) {
        return modal.querySelector('[data-review-field="' + name + '"]');
    }

    function section(modal, name) {
        return modal.querySelector('[data-review-section="' + name + '"]');
    }

    function setText(modal, name, value) {
        field(modal, name).textContent = value || "";
    }

    function setImage(modal, name, source) {
        field(modal, name).setAttribute("src", source || "");
    }

    function fillExpandableText(textElement, toggle, fullText) {
        const isLong = fullText.length > TEXT_LIMIT;
        textElement.textContent = isLong ? fullText.substring(0, TEXT_LIMIT).trim() + "... " : fullText;
        toggle.textContent = toggle.dataset.seeMoreText;
        toggle.classList.toggle("d-none", !isLong);
        toggle.dataset.fullText = fullText;
        toggle.dataset.expanded = "0";
    }

    function parseList(raw) {
        try {
            return JSON.parse(raw || "[]");
        } catch (error) {
            return [];
        }
    }

    function fillAttachments(modal, reviewId, urls) {
        const container = field(modal, "attachments");
        container.replaceChildren();
        urls.forEach(function (url) {
            const link = document.createElement("a");
            link.setAttribute("href", url);
            link.setAttribute("data-lightbox", "review_attachment" + reviewId);
            const image = document.createElement("img");
            image.className = "w-50px aspect-1 rounded";
            image.setAttribute("src", url);
            image.setAttribute("alt", container.dataset.imageAlt);
            link.appendChild(image);
            container.appendChild(link);
        });
    }

    function fillOrderLines(modal, lines) {
        const body = field(modal, "order-lines");
        body.replaceChildren();
        lines.forEach(function (line) {
            const row = document.createElement("tr");
            [line.variant || "-", line.qty, line.price].forEach(function (value, index) {
                const cell = document.createElement("td");
                if (index === 1) {
                    cell.className = "text-center";
                } else if (index === 2) {
                    cell.className = "text-end";
                }
                cell.textContent = value;
                row.appendChild(cell);
            });
            body.appendChild(row);
        });
        section(modal, "order-lines").classList.toggle("d-none", lines.length === 0);
    }

    function replyField(block, name) {
        return block.querySelector('[data-reply-field="' + name + '"]');
    }

    function buildReplyBlock(template, reply) {
        const block = template.content.firstElementChild.cloneNode(true);
        replyField(block, "label").textContent = reply.label || "";
        replyField(block, "date").textContent = reply.date || "";
        replyField(block, "time").textContent = reply.time || "";
        replyField(block, "name").textContent = reply.name || "";
        replyField(block, "image").setAttribute("src", reply.image || "");
        replyField(block, "verified").classList.toggle("d-none", Number(reply.verified) !== 1);
        const textElement = replyField(block, "text");
        fillExpandableText(textElement, textElement.parentElement.querySelector(".review-text-toggle"), reply.text || "");
        return block;
    }

    function fillReplies(modal, data) {
        const replies = parseList(data.replies);
        const list = field(modal, "replies");
        const template = field(modal, "reply-template");
        list.replaceChildren();
        replies.forEach(function (reply) {
            list.appendChild(buildReplyBlock(template, reply));
        });
        section(modal, "replies").classList.toggle("d-none", replies.length === 0);
    }

    function fillModal(modal, trigger) {
        const data = trigger.dataset;
        setText(modal, "id", data.reviewId);
        setText(modal, "rating", data.rating);
        setText(modal, "date", data.date);
        setText(modal, "time", data.time);
        setText(modal, "customer-name", data.customerName);
        setImage(modal, "customer-image", data.customerImage);
        setText(modal, "product-name", data.productName);
        setImage(modal, "product-image", data.productImage);
        field(modal, "product-name").setAttribute("title", data.productDeleted === "1" ? data.productDeletedText : "");

        const commentElement = field(modal, "comment");
        fillExpandableText(commentElement, commentElement.parentElement.querySelector(".review-text-toggle"), data.comment || commentElement.dataset.emptyText);

        fillAttachments(modal, data.reviewId, parseList(data.attachments));
        fillOrderLines(modal, parseList(data.orderLines));
        fillReplies(modal, data);
    }

    function clearModal(modal) {
        field(modal, "attachments").replaceChildren();
        field(modal, "order-lines").replaceChildren();
        field(modal, "replies").replaceChildren();
    }

    document.addEventListener("show.bs.modal", function (event) {
        const modal = event.target;
        if (modal.id !== MODAL_ID || !event.relatedTarget) {
            return;
        }
        fillModal(modal, event.relatedTarget);
    });

    document.addEventListener("hidden.bs.modal", function (event) {
        if (event.target.id === MODAL_ID) {
            clearModal(event.target);
        }
    });

    document.addEventListener("click", function (event) {
        const toggle = event.target.closest("#" + MODAL_ID + " .review-text-toggle");
        if (!toggle) {
            return;
        }
        const textElement = toggle.parentElement.querySelector("span");
        const fullText = toggle.dataset.fullText;
        const expanded = toggle.dataset.expanded === "1";
        textElement.textContent = expanded ? fullText.substring(0, TEXT_LIMIT).trim() + "... " : fullText;
        toggle.textContent = expanded ? toggle.dataset.seeMoreText : toggle.dataset.seeLessText;
        toggle.dataset.expanded = expanded ? "0" : "1";
    });
})();

"use strict";

$(document).ready(() => {
    const progressText = $("#chatting-upload-progress");

    function reinitTooltips() {
        $('[data-bs-toggle="tooltip"]')
            .tooltip("dispose")
            .tooltip({ container: "body", placement: "top" });
    }

    $("#chatting-messages-section").on("scroll", function() {
        $('[data-bs-toggle="tooltip"]').tooltip("hide");
    });

    const rowLabels = $("#chatting-row-labels");

    function syncSelectedConversation(userId) {
        if (!window.history?.replaceState) return;

        const url = new URL(window.location.href);
        url.searchParams.set($("#chatting-post-url").data("param"), userId);
        window.history.replaceState({}, "", url);
    }

    function decreaseTabCount(amount) {
        if (amount < 1) return;

        const $badge = $(".nav-link.active .chat-tab-count");
        const remaining = (parseInt($badge.text(), 10) || 0) - amount;

        remaining > 0 ? $badge.text(remaining) : $badge.remove();
    }

    function composerHasContent() {
        const hasText = ($("#msgInputValue").val() || "").trim().length > 0;
        const hasMedia = typeof selectedImages !== "undefined" && selectedImages.length > 0;
        const hasFiles = typeof selectedFiles !== "undefined" && selectedFiles.length > 0;

        return hasText || hasMedia || hasFiles;
    }

    function updateSendState() {
        $("#msgSendBtn").prop("disabled", !composerHasContent());
    }

    $("#msgInputValue").on("input", updateSendState);
    $(document).on("change", "#select-media, #select-file", () => setTimeout(updateSendState, 0));
    $(document).on("click", ".img-clear, .remove-file", () => setTimeout(updateSendState, 0));
    updateSendState();

    function refreshActiveRow(text) {
        const $row = $(".get-ajax-message-view.active");
        const preview = (text || "").trim() || rowLabels.data("attachment");

        $row.find(".chat-row-preview").html(
            $("<span>").addClass("text-dark").text(rowLabels.data("you") + ":")
        ).append(" " + preview);
        $row.find(".chat-row-time").text(rowLabels.data("just-now"));
    }

    const messagesSection = $("#chatting-messages-section");

    function isMessagesSectionScrollable() {
        const section = messagesSection[0];

        return section.scrollHeight > section.clientHeight + 1;
    }

    function fillMessagesSection() {
        if (messagesSection.length && !isMessagesSectionScrollable()) loadOlderMessages();
    }

    function setMessagesPaging(hasMore) {
        messagesSection.data("has-more", hasMore ? 1 : 0).data("next-page", 2);
        fillMessagesSection();
    }

    function loadOlderMessages() {
        if (!messagesSection.data("has-more") || messagesSection.data("loading")) return;

        const counterpartyId = $("#current-user-hidden-id").val();

        messagesSection.data("loading", true);

        $.ajax({
            url: $("#chatting-post-url").data("url") + counterpartyId,
            type: "GET",
            data: { page: messagesSection.data("next-page") },
            success: function(response) {
                if ($("#current-user-hidden-id").val() !== counterpartyId) return;

                const $incoming = $("<div>").html(response.chattingMessages);
                const firstDivider = $incoming.find(".chat-day-divider").first().text().trim();
                const $lastDivider = messagesSection.children(".chat-day-divider").last();

                if (firstDivider !== "" && $lastDivider.text().trim() === firstDivider) {
                    $lastDivider.remove();
                }

                messagesSection.append($incoming.children());
                messagesSection.data("next-page", messagesSection.data("next-page") + 1);
                messagesSection.data("has-more", response.hasMore ? 1 : 0);
                reinitTooltips();
            },
            error: function() {
                messagesSection.data("has-more", 0);
            },
            complete: function() {
                messagesSection.data("loading", false);
                fillMessagesSection();
            }
        });
    }

    messagesSection.on("scroll", function() {
        const distanceFromTop = this.scrollHeight - this.clientHeight - Math.abs(this.scrollTop);

        if (distanceFromTop < 80) loadOlderMessages();
    });

    fillMessagesSection();

    function threadParams($panel, page) {
        const params = {
            page: page,
            search: ($panel.find(".thread-search-input").val() || "").trim()
        };

        if ($panel.data("active-param")) {
            params[$panel.data("active-param")] = $panel.data("active-id");
        }

        return params;
    }

    function renderThreadPage($panel, response, replace) {
        const $rows = $panel.find(".thread-rows");

        if (replace) $rows.empty();

        $rows.append(response.conversations);
        $panel.data("has-more", response.hasMore ? 1 : 0);
        $panel.find(".thread-load-more").toggleClass("d-none", !response.hasMore);
        $panel
            .find(".thread-no-result")
            .toggleClass("d-none", $rows.children().length > 0);
    }

    function loadThreadPage($panel, replace) {
        if (!replace && ($panel.data("loading") || !$panel.data("has-more"))) return;

        const pendingRequest = $panel.data("request");

        if (pendingRequest) pendingRequest.abort();

        const page = replace ? 1 : $panel.data("next-page");

        $panel.data("loading", true);

        const request = $.ajax({
            url: $panel.data("url"),
            type: "GET",
            data: threadParams($panel, page),
            success: function(response) {
                renderThreadPage($panel, response, replace);
                $panel.data("next-page", page + 1);
            },
            complete: function() {
                if ($panel.data("request") !== request) return;

                $panel.data("loading", false).data("request", null);
            }
        });

        $panel.data("request", request);
    }

    $(document).on("click", ".thread-load-more-button", function() {
        loadThreadPage($(this).closest("[data-thread-panel]"), false);
    });

    $("[data-thread-panel] .inbox_chat").on("scroll", function() {
        const nearBottom = this.scrollHeight - this.clientHeight - this.scrollTop < 80;

        if (nearBottom) loadThreadPage($(this).closest("[data-thread-panel]"), false);
    });

    let filterTimer = null;
    $(".thread-search-input").on("input", function() {
        const $panel = $(this).closest("[data-thread-panel]");

        clearTimeout(filterTimer);
        filterTimer = setTimeout(() => loadThreadPage($panel, true), 300);
    });

    $(".thread-search-form").on("submit", function(event) {
        event.preventDefault();
        loadThreadPage($(this).closest("[data-thread-panel]"), true);
    });

    $(document).on("click", ".get-ajax-message-view", function() {
        const userId = $(this).data("user-id");

        const $unreadPill = $("#count-unread-messages-" + userId);

        $(".get-ajax-message-view").removeClass("bg-soft-secondary active");
        $(this).addClass("bg-soft-secondary active");
        decreaseTabCount(parseInt($unreadPill.text(), 10) || 0);
        $unreadPill.remove();

        $.ajaxSetup({
            headers: {
                "X-XSRF-TOKEN": $('meta[name="csrf-token"]').attr("content")
            }
        });

        $.ajax({
            url: $("#chatting-post-url").data("url") + userId,
            type: "GET",
            beforeSend: function() {
                $("#loading").fadeIn();
            },
            success: function(response) {
                if (!response.userData) {
                    return;
                }

                $("#chatting-messages-section").html(response.chattingMessages);
                setMessagesPaging(response.hasMore);
                $("[data-thread-panel]").data("active-id", userId);
                $("#profile_image").attr("src", response.userData.image);
                $("#profile_name")
                    .text(response.userData.name)
                    .attr("href", response.userData.detailsRoute);
                $("#profile_phone")
                    .text(response.userData.phone)
                    .attr("href", "tel:" + response.userData.phone.replace(/\s+/g, ""));
                $("#current-user-hidden-id").val(userId);
                syncSelectedConversation(userId);
                $(".user-details-route").attr("href", response.userData.detailsRoute);
                $(".get-ajax-message-view.active")[0].scrollIntoView({
                    behavior: "auto",
                    block: "nearest",
                    inline: "center"
                });
            },
            complete: function() {
                $("#loading").fadeOut();
                reinitTooltips();
            }
        });
    });

    $(".chatting-messages-ajax-form").on("submit", async function(event) {
        event.preventDefault();

        if (!composerHasContent()) {
            toastMagic.warning(rowLabels.data("empty"));
            return false;
        }

        const totalFilesCount = selectedFiles?.length + selectedImages?.length;
        if (!(await validateFormHelper($(this)))) return false;
        const formData = new FormData(this);
        const $form = $(this);

        function hideProgress() {
            $(".circle-progress")
                .find(".text")
                .text(progressText.data("uploaded"));
            $(".circle-progress").hide();
        }

        $.ajaxSetup({
            headers: {
                "X-XSRF-TOKEN": $('meta[name="csrf-token"]').attr("content")
            }
        });

        $.ajax({
            type: "POST",
            url: $("#chatting-post-url").data("url"),
            data: formData,
            processData: false,
            contentType: false,
            xhr: function() {
                const xhr = new window.XMLHttpRequest();
                xhr.upload.addEventListener(
                    "progress",
                    function(event) {
                        if (!event.lengthComputable || totalFilesCount < 1) return;

                        const percentComplete = (event.loaded / event.total) * 100;
                        $(".circle-progress").show();
                        $(".circle-progress")
                            .find(".text")
                            .text(progressText.data("uploading"));
                        $(".circle-progress")
                            .find("#bar")
                            .attr("stroke-dashoffset", 100 - percentComplete);
                    },
                    false
                );
                return xhr;
            },
            beforeSend: function() {
                $("#msgSendBtn").attr("disabled", true);
                $("#loading").fadeIn();
            },
            success: function(response) {
                if (
                    response?.status?.toString() === "error" &&
                    response?.message?.toString() !== ""
                ) {
                    toastMagic.error(response?.message);
                    return;
                }

                $("#chatting-messages-section").html(response.chattingMessages);
                setMessagesPaging(response.hasMore);
                refreshActiveRow($("#msgInputValue").val());
                $("#msgInputValue").val("");
                $(".image-array").empty();
                $(".file-array").empty();
                document.getElementById("selected-files-container").innerHTML = "";
                document.getElementById("selected-media-container").innerHTML = "";
                selectedFiles = [];
                selectedImages = [];
                updateSendState();
                setTimeout(hideProgress, 1000);
            },
            error: function(error) {
                if (error.status === 413) {
                    toastMagic.warning($("#message-media-error").data("text"));
                } else {
                    try {
                        toastMagic.warning(JSON.parse(error.responseText).message);
                    } catch (exception) {
                        toastMagic.error($("#message-media-error").data("text"));
                    }
                }

                setTimeout(hideProgress, 1000);
            },
            complete: function() {
                $("#loading").fadeOut();
                $(".circle-progress").hide();
                updateSendState();
                reinitTooltips();
                formSubmitCleanup($form);
            }
        });
    });

    $("#msgInputValue").on("keydown", function(event) {
        if (event.key !== "Enter" || event.shiftKey) return;

        event.preventDefault();

        if (!composerHasContent()) return;

        $(".chatting-messages-ajax-form").submit();
    });

    $(document).on("click", '[data-bs-target^="#imgViewModal"]', function() {
        const $modal = $($(this).attr("data-bs-target"));
        const $carousel = $modal.find(".imgView-slider");
        const slideCount = $modal.find(".imgView-item").length;

        if ($carousel.hasClass("owl-loaded")) {
            $carousel.trigger("destroy.owl.carousel").removeClass("owl-loaded");
            $carousel.html($carousel.find(".owl-stage-outer").html());
        }

        const imgView = $carousel.owlCarousel({
            items: 1,
            loop: false,
            margin: 0,
            nav: false,
            dots: false,
            mouseDrag: slideCount > 1,
            touchDrag: slideCount > 1,
            autoplay: false,
            smartSpeed: 500,
            onChanged: function(event) {
                const currentIndex = event.item.index;
                $modal
                    .find(".imgView-owl-prev")
                    .prop("disabled", currentIndex === 0)
                    .toggleClass("disabled", currentIndex === 0);
                $modal
                    .find(".imgView-owl-next")
                    .prop("disabled", currentIndex === slideCount - 1)
                    .toggleClass("disabled", currentIndex === slideCount - 1);
            }
        });

        if (slideCount <= 1) {
            $modal.find(".imgView-owl-prev, .imgView-owl-next").hide();
            return;
        }

        $modal.find(".imgView-owl-prev, .imgView-owl-next").show();
        $modal
            .find(".imgView-owl-prev")
            .off("click")
            .on("click", function() {
                imgView.trigger("prev.owl.carousel");
            });
        $modal
            .find(".imgView-owl-next")
            .off("click")
            .on("click", function() {
                imgView.trigger("next.owl.carousel");
            });

        imgView.trigger("to.owl.carousel", [$(this).data("index"), 0]);
    });

    $(document).on("show.bs.modal", ".imgViewModal", function() {
        $('[data-bs-toggle="tooltip"]').tooltip("dispose");
    });

    $(document).on("hidden.bs.modal", ".imgViewModal", function() {
        reinitTooltips();
    });
});

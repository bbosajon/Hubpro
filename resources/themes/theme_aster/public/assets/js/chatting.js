"use strict";

$(document).ready(function () {
    function reinitTooltips() {
        document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(el => {
            const existing = bootstrap.Tooltip.getInstance(el);
            if (existing) {
                existing.dispose();
            }
            new bootstrap.Tooltip(el, { trigger: 'hover' });
        });;
    }

    $("#myInput").on("keyup", function (e) {
        var value = $(this).val().toLowerCase();
        $(".list_filter").filter(function () {
            $(this).toggle($(this).text().toLowerCase().indexOf(value) > -1);
        });
    });

    $("#chat-search-form").on("submit", function (e) {
        e.preventDefault();
    });

    imageViewer();
    toggleVideo();
    namePdf();
    manipulateTooltip();
    downloadZip();
    ajaxFormRenderChattingMessages();

    function ajaxFormRenderChattingMessages() {
        scrollToBottom();
        $(".chatting-messages-form").on("submit", function (event) {
            event.preventDefault();
            let userId = $(".get-ajax-message-view.active").data("user-id");
            let actionURL = $("#chatting-post-url").data("url") + userId;
            let totalFilesCount = selectedFiles?.length + selectedImages?.length;
            let formData = new FormData(this);
            $.ajaxSetup({
                headers: {
                    "X-XSRF-TOKEN": $('meta[name="csrf-token"]').attr("content"),
                },
            });
            $.ajax({
                type: "POST",
                url: actionURL,
                data: formData,
                processData: false,
                contentType: false,
                xhr: function() {
                    var xhr = new window.XMLHttpRequest();
                    xhr.upload.addEventListener(
                        "progress",
                        function(evt) {
                            if (evt.lengthComputable) {
                                if (totalFilesCount > 0) {
                                    var percentComplete =
                                        (evt.loaded / evt.total) * 100;
                                    $(".circle-progress").show();
                                    $(".circle-progress")
                                        .find(".text")
                                        .text(`Uploading ${totalFilesCount} files`);
                                    $(".circle-progress")
                                        .find("#bar")
                                        .attr(
                                            "stroke-dashoffset",
                                            100 - percentComplete
                                        );
                                }
                            }
                        },
                        false
                    );
                    return xhr;
                },
                beforeSend: function () {
                    $("#message-send-button").attr("disabled", true);
                },
                success: function (response) {
                    if (response?.status?.toString() === 'error' && response?.message?.toString() !== '') {
                        toastMagic.error(response?.message);
                        return;
                    }

                    $("#chatting-messages-section").html(response.chattingMessages);
                    resetMessagePaging(response.hasMore);
                    $("#msgInputValue").val("");
                    $(".image-array").empty();
                    $(".file-array").empty();
                    let container = document.getElementById(
                        "selected-files-container"
                    );
                    let containerImage = document.getElementById(
                        "selected-media-container"
                    );
                    container.innerHTML = "";
                    containerImage.innerHTML = "";
                    selectedFiles = [];
                    selectedImages = [];
                    scrollToBottom();
                    toggleVideo();
                    downloadZip();
                    namePdf();
                    manipulateTooltip();

                    if (response.errors) {
                        for (
                            let index = 0;
                            index < response.errors.length;
                            index++
                        ) {
                            toastMagic.error(response.errors[index].message);
                        }
                    } else if (response.error) {
                        toastMagic.error(response.error);
                    }

                    setTimeout(() => {
                        $(".circle-progress").find(".text").text(`Uploaded ${totalFilesCount} files`);
                        $(".circle-progress").hide();
                    }, 1000)
                },
                complete: function () {
                    $(".circle-progress").hide();
                    $("#message-send-button").removeAttr("disabled");
                    reinitTooltips();

                    setTimeout(() => {
                        $(".circle-progress").find(".text").text(`Uploaded ${totalFilesCount} files`);
                        $(".circle-progress").hide();
                    }, 1000)
                },
                error: function (error) {
                    if (error.status === 413) {
                        toastMagic.warning($('#message-media-error').data("text"));
                    } else {
                        try {
                            const errorData = JSON.parse(error.responseText);
                            if (errorData.message) {
                                toastMagic.warning(errorData.message);
                            } else {
                                toastMagic.warning("An unknown error occurred.");
                            }
                        } catch (e) {
                            toastMagic.error($('#message-media-error').data("text"));
                            console.error("Error parsing response:", e, error);
                        }
                    }

                    setTimeout(() => {
                        $(".circle-progress").find(".text").text(`Uploaded ${totalFilesCount} files`);
                        $(".circle-progress").hide();
                    }, 1000)
                },
            });
        });
    }

    function scrollToBottom() {
        try {
            $(".scroll_msg").data("auto-scrolling", true);
            $(".scroll_msg")
                .stop()
                .animate({scrollTop: $(".scroll_msg")[0].scrollHeight}, 1000, function () {
                    $(this).data("auto-scrolling", false);
                });
        } catch (e) {
        }
    }

    function resetMessagePaging(hasMore) {
        $("#chatting-messages-section").data("next-page", 2).data("has-more", hasMore ? 1 : 0);
        $(".message-load-more").toggleClass("d-none", !hasMore);
        fillMessagesUntilScrollable();
    }

    function fillMessagesUntilScrollable() {
        const section = $("#chatting-messages-section")[0];

        if (section && $(section).data("has-more") && section.scrollHeight <= section.clientHeight) {
            loadOlderMessages();
        }
    }

    function loadOlderMessages() {
        const messagesSection = $("#chatting-messages-section");
        const userId = messagesSection.data("open-user-id") ?? $(".get-ajax-message-view.active").data("user-id");

        if (!messagesSection.length || userId === undefined) return;
        if (messagesSection.data("open-user-id") === undefined) messagesSection.data("open-user-id", userId);
        if (!messagesSection.data("has-more") || messagesSection.data("loading")) return;

        messagesSection.data("loading", true);

        $.ajax({
            url: $("#chatting-post-url").data("url") + userId,
            type: "GET",
            data: { page: messagesSection.data("next-page") },
            success: function (response) {
                if (messagesSection.data("open-user-id") !== userId) return;
                const section = messagesSection[0];
                const previousHeight = section.scrollHeight;
                const incoming = $("<div>").html(response.chattingMessages);

                incoming.find("#down").remove();
                messagesSection.prepend(incoming.children());
                section.scrollTop = section.scrollHeight - previousHeight + section.scrollTop;
                messagesSection.data("next-page", messagesSection.data("next-page") + 1);
                messagesSection.data("has-more", response.hasMore ? 1 : 0);
                $(".message-load-more").toggleClass("d-none", !response.hasMore);
                toggleVideo();
                downloadZip();
                namePdf();
                reinitTooltips();
            },
            complete: function () {
                messagesSection.data("loading", false);
                fillMessagesUntilScrollable();
            },
        });
    }

    $(document).on("click", ".message-load-more-button", function () {
        loadOlderMessages();
    });

    fillMessagesUntilScrollable();

    $("#chatting-messages-section").on("scroll", function () {
        if (!$(this).data("auto-scrolling") && this.scrollTop < 80) {
            loadOlderMessages();
        }
    });

    function loadThreadPage(threadPanel, replace) {
        if (threadPanel.data("loading")) return;
        if (!replace && !threadPanel.data("has-more")) return;

        const page = replace ? 1 : threadPanel.data("next-page");
        const activeUserId = $(".get-ajax-message-view.active").data("user-id");

        threadPanel.data("loading", true);

        $.ajax({
            url: threadPanel.data("url"),
            type: "GET",
            data: { page: page, search: ($("#search-value").val() || "").trim() },
            success: function (response) {
                if (replace) threadPanel.find(".get-ajax-message-view, #no-result").remove();

                threadPanel.find(".thread-load-more").before(response.html);

                if (threadPanel.find(".get-ajax-message-view").length === 0 && threadPanel.find("#no-result").length === 0) {
                    threadPanel.find(".thread-load-more").before(
                        $("<div>", { id: "no-result", class: "text-center text-muted py-3", text: $("#no-result-content").data("text") })
                    );
                }
                threadPanel.find(".get-ajax-message-view").removeClass("active");
                threadPanel.find('.get-ajax-message-view[data-user-id="' + activeUserId + '"]').addClass("active");
                threadPanel.data("next-page", page + 1);
                threadPanel.data("has-more", response.hasMore ? 1 : 0);
                threadPanel.find(".thread-load-more").toggleClass("d-none", !response.hasMore);
            },
            complete: function () {
                threadPanel.data("loading", false);
                fillThreadsUntilScrollable(threadPanel);
            },
        });
    }

    function fillThreadsUntilScrollable(threadPanel) {
        const panel = threadPanel[0];

        if (panel && threadPanel.data("has-more") && panel.scrollHeight <= panel.clientHeight) {
            loadThreadPage(threadPanel, false);
        }
    }

    let threadSearchTimer = null;

    $("#search-value").on("keyup", function () {
        clearTimeout(threadSearchTimer);
        threadSearchTimer = setTimeout(function () {
            loadThreadPage($("[data-thread-panel]"), true);
        }, 400);
    });

    $(document).on("click", ".thread-load-more-button", function () {
        loadThreadPage($(this).closest("[data-thread-panel]"), false);
    });

    $("[data-thread-panel]").on("scroll", function () {
        if (this.scrollHeight - this.clientHeight - this.scrollTop < 80) {
            loadThreadPage($(this), false);
        }
    });

    $("[data-thread-panel]").each(function () {
        fillThreadsUntilScrollable($(this));
    });

    function imageViewer() {
        const videoIcon = $("#get-video-preview-icon").data("icon");
        const $modal = $(
            '<div class="modal fade imgViewModal" id="imgViewModal" tabindex="-1" role="dialog" aria-modal="true">' +
                '<div class="modal-dialog modal-lg modal-dialog-centered">' +
                    '<div class="modal-content bg-transparent border-0">' +
                        '<div class="modal-body pt-0">' +
                            '<div class="imgView-slider owl-theme owl-carousel" dir="ltr"></div>' +
                            '<div class="imgView-slider_buttons d-flex justify-content-center" dir="ltr">' +
                                '<button type="button" class="btn owl-btn imgView-owl-prev"><i class="bi bi-chevron-left"></i></button>' +
                                '<button type="button" class="btn owl-btn imgView-owl-next"><i class="bi bi-chevron-right"></i></button>' +
                            '</div>' +
                        '</div>' +
                    '</div>' +
                '</div>' +
            '</div>'
        ).appendTo("body");
        const $carousel = $modal.find(".imgView-slider");

        function buildSlide(path, isVideo) {
            const $slide = $(
                '<div class="imgView-item">' +
                    '<div class="d-flex justify-content-between align-items-end">' +
                        '<a download class="d-flex align-items-center gap-2 mb-2">' +
                            '<div class="btn btn--download d-flex justify-content-center align-items-center"><i class="bi bi-download"></i></div>' +
                            '<h6 class="text-white text-underline mb-0"></h6>' +
                        '</a>' +
                        '<button type="button" class="btn btn-close p-1 border-0" data-bs-dismiss="modal" aria-label="Close"><i class="bi bi-x-lg"></i></button>' +
                    '</div>' +
                    '<div class="image-wrapper"><div class="position-relative"></div></div>' +
                '</div>'
            );
            $slide.find("a").attr("href", path);
            $slide.find("h6").text(isVideo ? "Download Video" : "Download Image");
            const $holder = $slide.find(".position-relative");
            if (isVideo) {
                const $video = $('<video class="rounded video-element" width="450" height="260" preload="metadata"></video>');
                $video.append($('<source type="video/mp4">').attr("src", path));
                $video.append($('<source type="video/ogg">').attr("src", path));
                const $play = $('<button type="button" class="btn video-play-btn modal_video-play-btn p-1"></button>')
                    .append($('<img height="14" alt="Play">').attr("src", videoIcon));
                $holder.append($video, $play);
                $play.on("click", function () {
                    $video[0].controls = true;
                    $video[0].play();
                    $play.remove();
                });
                $video.on("play", function () {
                    $play.remove();
                });
                $video.on("pause", function () {
                    if (!$holder.find(".modal_video-play-btn").length) {
                        $holder.append($play);
                    }
                });
            } else {
                $holder.append($('<div class="image-wrapper"></div>').append($('<a download class="position-relative"></a>').attr("href", path).append($('<img loading="lazy" decoding="async" class="image" alt="">').attr("src", path))));
            }
            return $slide;
        }

        function syncNavigation(currentIndex, slideCount) {
            $modal.find(".imgView-owl-prev").prop("disabled", currentIndex === 0).toggleClass("disabled", currentIndex === 0);
            $modal.find(".imgView-owl-next").prop("disabled", currentIndex === slideCount - 1).toggleClass("disabled", currentIndex === slideCount - 1);
        }

        $modal.on("show.bs.modal", function (event) {
            const $trigger = $(event.relatedTarget || (event.originalEvent && event.originalEvent.relatedTarget));
            const $thumbnails = $trigger.closest(".zip-images").find('[data-bs-target="#imgViewModal"]');
            if (!$thumbnails.length) {
                return;
            }
            const slideCount = $thumbnails.length;

            $carousel.empty();
            $thumbnails.each(function () {
                $carousel.append(buildSlide($(this).attr("data-path"), $(this).find("video").length > 0));
            });

            $carousel.owlCarousel({
                items: 1,
                loop: false,
                margin: 0,
                nav: false,
                dots: false,
                mouseDrag: slideCount > 1,
                touchDrag: slideCount > 1,
                autoplay: false,
                smartSpeed: 500,
                onChanged: function (changeEvent) {
                    syncNavigation(changeEvent.item.index, slideCount);
                }
            });
            $modal.find(".imgView-owl-prev, .imgView-owl-next").toggle(slideCount > 1);
            if (slideCount > 1) {
                $carousel.trigger("to.owl.carousel", [$thumbnails.index($trigger), 0]);
            }
        });

        $modal.on("hidden.bs.modal", function () {
            $carousel.trigger("destroy.owl.carousel").removeClass("owl-loaded owl-hidden").empty();
        });

        $modal.on("click", ".imgView-owl-prev", function () {
            $carousel.trigger("prev.owl.carousel");
        });

        $modal.on("click", ".imgView-owl-next", function () {
            $carousel.trigger("next.owl.carousel");
        });
    }


    function toggleVideo() {
        $(".modal_video-play-btn").on("click", function () {
            const videoElement = $(this).siblings("video")[0];

            if (videoElement) {
                videoElement.controls = true;
                videoElement.play();
            }

            $(this).remove();
        });

        $("video").on("play", function () {
            $(this).siblings(".modal_video-play-btn").remove();
        });

        $("video").on("pause", function () {
            const videoElement = this;
            if (!$(videoElement).siblings(".modal_video-play-btn").length) {
                const iconSrc = $("#get-video-preview-icon").data("icon");
                const playButton = $("<button>", {
                    type: "button",
                    class: "btn video-play-btn modal_video-play-btn p-1",
                    html: `<img src="${iconSrc}" alt="Play">`,
                });

                playButton.insertAfter(videoElement);

                playButton.on("click", function () {
                    videoElement.controls = true;
                    videoElement.play();
                    $(this).remove();
                });
            }
        });
    }


    function downloadZip() {
        $('.zip-download').on("click", function (event) {
            event.preventDefault();

            const zipWrapper = $(this).closest(".zip-wrapper").find(".zip-images");
            if (!zipWrapper.length) {
                console.error("No .zip-images container found.");
                return;
            }

            const zip = new JSZip();
            const zipFolder = zip.folder("files");
            const images = zipWrapper.find("img");
            const videos = zipWrapper.find("video");

            if (images.length === 0 && videos.length === 0) {
                console.error("No images or videos found to zip.");
                return;
            }

            const mediaPromises = [];

            images.each((index, img) => {
                const imgUrl = $(img).attr("src");
                const filename = `image_${index + 1}.png`;

                mediaPromises.push(
                    fetch(imgUrl)
                        .then((response) => {
                            if (!response.ok) {
                                throw new Error(`Failed to fetch image: ${imgUrl}`);
                            }
                            return response.blob();
                        })
                        .then((blob) => zipFolder.file(filename, blob))
                        .catch((error) =>
                            console.error(
                                `Error fetching image (${filename}):`,
                                error
                            )
                        )
                );
            });

            videos.each((index, video) => {
                const videoUrl = $(video).find("source").first().attr("src");
                const filename = `video_${index + 1}.mp4`;

                if (videoUrl) {
                    mediaPromises.push(
                        fetch(videoUrl)
                            .then((response) => {
                                if (!response.ok) {
                                    throw new Error(
                                        `Failed to fetch video: ${videoUrl}`
                                    );
                                }
                                return response.blob();
                            })
                            .then((blob) => zipFolder.file(filename, blob))
                            .catch((error) =>
                                console.error(
                                    `Error fetching video (${filename}):`,
                                    error
                                )
                            )
                    );
                }
            });

            Promise.all(mediaPromises)
                .then(() => zip.generateAsync({type: "blob"}))
                .then((content) => saveAs(content, "files.zip"))
                .catch((error) => console.error("Error generating ZIP:", error));
        });
    }


    function namePdf() {
        $(".pdf-file-name").each(function () {
            const text = $(this).text().trim();
            const lastDotIndex = text.lastIndexOf(".");

            if (lastDotIndex !== -1) {
                const namePart = text.slice(0, lastDotIndex);
                const extension = text.slice(lastDotIndex);
                const maxLength = 20;

                if (namePart.length > maxLength) {
                    const truncatedName =
                        namePart.slice(0, maxLength - extension.length - 3) +
                        "..." +
                        extension;
                    $(this).text(truncatedName);
                } else {
                    $(this).text(text);
                }
            }
        });
    }


    function manipulateTooltip() {
        $(document).on("show.bs.modal", ".imgViewModal", function () {
            const tooltipTriggerList = document.querySelectorAll(
                '[data-bs-toggle="tooltip"]'
            );
            tooltipTriggerList.forEach((tooltipTriggerEl) => {
                const tooltip = bootstrap.Tooltip.getInstance(tooltipTriggerEl);
                if (tooltip) {
                    tooltip.dispose();
                }
            });
        });

        $(document).on("hidden.bs.modal", ".imgViewModal", function () {
            const tooltipTriggerList = document.querySelectorAll(
                '[data-bs-toggle="tooltip"]'
            );
            tooltipTriggerList.forEach((tooltipTriggerEl) => {
                new bootstrap.Tooltip(tooltipTriggerEl, { trigger: 'hover' });
            });
        });


        const tooltipTriggerList = document.querySelectorAll(
            '[data-bs-toggle="tooltip"]'
        );
        tooltipTriggerList.forEach((tooltipTriggerEl) => {
            new bootstrap.Tooltip(tooltipTriggerEl, { trigger: 'hover' });
        });

    }

    $(document).on("click", ".get-ajax-message-view", function () {
        $(".get-ajax-message-view").removeClass("active");
        $(this).addClass("active");
        let userId = $(this).data("user-id");
        let actionURL = $("#chatting-post-url").data("url") + userId;
        $("#chatting-messages-section").data("open-user-id", userId);
        $("#count-unread-messages-" + userId).remove();
        $(".get-ajax-message-view").find(".chat-people-name h6").addClass("fw-normal");
        $(this).find(".chat-people-name h6").removeClass("fw-normal");

        $.ajaxSetup({
            headers: {
                "X-XSRF-TOKEN": $('meta[name="csrf-token"]').attr("content"),
            },
        });
        $.ajax({
            url: actionURL,
            type: "GET",
            beforeSend: function () {
                $("#loading").addClass("d-grid");
            },
            success: function (response) {
                if ($("#chatting-messages-section").data("open-user-id") !== userId) return;
                if (response.userData) {
                    $("#chatting-messages-section").empty().html(response.chattingMessages);
                    resetMessagePaging(response.hasMore);
                    $(".profile-image").attr("src", response.userData.image);
                    $(".profile-name").text(response.userData.name);
                    $(".profile-verified-badge").toggleClass("d-none", !response.userData.is_verified);
                    $("#profile_phone").text(response.userData.phone);
                    if (
                        parseInt(response.userData["temporary-close-status"]) === 1
                    ) {
                        $(".temporarily-closed-sticky-alert")
                            .removeClass("d-none")
                            .css({
                                display: "",
                            });
                    } else {
                        $(".temporarily-closed-sticky-alert")
                            .addClass("d-none")
                            .css({
                                display: "none",
                            });
                    }
                    $("#current-user-hidden-id").val(userId);
                    $(".get-ajax-message-view.active")[0].scrollIntoView({
                        behavior: "auto",
                        block: "nearest",
                        inline: "center",
                    });
                    scrollToBottom();
                    toggleVideo();
                    downloadZip();
                    namePdf();
                    manipulateTooltip();
                }
            },
            complete: function () {
                $("#loading").removeClass("d-grid");
                reinitTooltips();
            },
        });
    });

});


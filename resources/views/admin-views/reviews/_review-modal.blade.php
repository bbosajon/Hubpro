<div class="modal fade" id="review-view-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header border-0 pb-0 mb-3 d-flex justify-content-between align-items-center">
                <h3 class="m-0">{{ translate('Review') }} #<span data-review-field="id"></span></h3>
                <button type="button" class="btn btn-circle border-0 fs-12 text-body bg-section2 shadow-none"
                        style="--size: 2rem;" data-bs-dismiss="modal" aria-label="Close">
                    <i class="fi fi-sr-cross"></i>
                </button>
            </div>

            <div class="modal-body px-20 py-0 mb-30">
                <div
                    class="d-flex gap-3 flex-wrap flex-sm-nowrap justify-content-between align-items-center border-bottom mb-4 pb-4">
                    <div class="d-flex gap-2 align-items-center">
                        <img class="h-50px aspect-1 rounded border" data-review-field="product-image"
                             src="" alt="{{ translate('Product') }}">
                        <span class="fs-14 text-dark" data-review-field="product-name"></span>
                    </div>

                    <div
                        class="bg-section h-50px w-120 rounded-10 text-dark fs-20 fw-medium d-flex gap-2 align-items-center justify-content-center lh-1">
                        <span data-review-field="rating"></span>
                        <span><i class="fi fi-sr-star text-warning"></i></span>
                    </div>
                </div>

                <div class="mb-20 d-none" data-review-section="order-lines">
                    <h4 class="mb-2">{{ translate('Order') }}</h4>
                    <div class="bg-section p-3 p-sm-20 rounded-10">
                        <div class="table-responsive">
                            <table class="table table-borderless align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th>{{ translate('Variant') }}</th>
                                        <th class="text-center">{{ translate('Quantity') }}</th>
                                        <th class="text-end">{{ translate('Price') }}</th>
                                    </tr>
                                </thead>
                                <tbody data-review-field="order-lines"></tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="mb-20">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-2">
                        <h4 class="mb-0">{{ translate('Review') }}</h4>
                        <div class="d-flex gap-2 align-items-center">
                            <span data-review-field="date"></span>
                            <span class="d-none d-sm-block">|</span>
                            <span data-review-field="time"></span>
                        </div>
                    </div>
                    <div class="bg-section p-3 p-sm-20 rounded-10">
                        <div class="d-flex gap-2 align-items-center mb-2">
                            <img class="h-30 aspect-1 rounded-circle" data-review-field="customer-image"
                                 src="" alt="{{ translate('Customer') }}">
                            <span class="fs-14 text-dark fw-medium" data-review-field="customer-name"></span>
                        </div>
                        <p class="mb-0">
                            <span data-review-field="comment" data-empty-text="{{ translate('No comment found') }}"></span>
                            <a href="javascript:" class="review-text-toggle text-underline text-nowrap d-none"
                               data-see-more-text="{{ translate('See More') }}"
                               data-see-less-text="{{ translate('See Less') }}"></a>
                        </p>
                        <div class="d-flex flex-wrap gap-3 align-items-center mt-2" data-review-field="attachments"
                             data-image-alt="{{ translate('Image') }}"></div>
                    </div>
                </div>

                <div class="d-none" data-review-section="replies">
                    <template data-review-field="reply-template">
                        <div class="mb-3">
                            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-2">
                                <h4 class="mb-0" data-reply-field="label"></h4>
                                <div class="d-flex gap-2 align-items-center">
                                    <span data-reply-field="date"></span>
                                    <span class="d-none d-sm-block">|</span>
                                    <span data-reply-field="time"></span>
                                </div>
                            </div>
                            <div class="bg-section p-3 p-sm-20 rounded-10">
                                <div class="d-flex gap-2 align-items-center mb-2">
                                    <img class="h-30 aspect-1 rounded-circle" data-reply-field="image" src="" alt="">
                                    <span class="d-flex align-items-center gap-1">
                                        <span class="fs-14 text-dark fw-medium" data-reply-field="name"></span>
                                        <span class="d-none" data-reply-field="verified">
                                        @include('admin-views.vendor.partials._verified-badge', ['isVerified' => true, 'size' => 14])
                                        </span>
                                    </span>
                                </div>
                                <p class="mb-0">
                                    <span data-reply-field="text"></span>
                                    <a href="javascript:" class="review-text-toggle text-underline text-nowrap d-none"
                                       data-see-more-text="{{ translate('See More') }}"
                                       data-see-less-text="{{ translate('See Less') }}"></a>
                                </p>
                            </div>
                        </div>
                    </template>
                    <div data-review-field="replies"></div>
                </div>
            </div>
        </div>
    </div>
</div>

@pushOnce('script', 'admin-review-modal-js')
    <script src="{{ dynamicAsset(path: 'public/assets/back-end/js/admin/review-modal.js') }}"></script>
@endPushOnce

<div class="offcanvas offcanvas-end" tabindex="-1" id="categoryDetailsOffcanvas"
     aria-labelledby="categoryDetailsOffcanvasLabel" style="--bs-offcanvas-width: 500px;">
    <div class="offcanvas-header bg-body">
        <h3 class="mb-0" id="categoryDetailsOffcanvasLabel">
            @if ($categoryPosition == 1)
                {{ translate('Sub Category') }}
            @elseif ($categoryPosition == 2)
                {{ translate('Sub Sub Category') }}
            @else
                {{ translate('Category') }}
            @endif
            #<span data-detail="id"></span>
        </h3>
        <button type="button" class="btn btn-circle bg-white text-dark fs-10" style="--size: 1.5rem;"
                data-bs-dismiss="offcanvas" aria-label="{{ translate('Close') }}">
            <i class="fi fi-rr-cross d-flex"></i>
        </button>
    </div>

    <div class="offcanvas-body d-flex flex-column gap-20">
        <div class="p-12 p-sm-20 bg-section rounded">
            <div class="d-flex align-items-center gap-3 mb-20">
                <div class="avatar-60 d-flex align-items-center rounded overflow-hidden d-none" data-detail="icon-wrapper">
                    <img class="w-100 h-100 object-fit-cover" alt="" src="" data-detail="icon">
                </div>
                <h3 class="mb-0 overflow-wrap-anywhere" data-detail="name"></h3>
            </div>

            <table class="w-100">
                <tbody>
                @if ($categoryPosition == 1 || $categoryPosition == 2)
                    <tr>
                        <td class="py-1 text-nowrap min-w-180">{{ translate('Main Category') }}</td>
                        <td class="py-1 px-2">:</td>
                        <td class="py-1 text-dark fw-medium overflow-wrap-anywhere" data-detail="main-category"></td>
                    </tr>
                @endif
                @if ($categoryPosition == 2)
                    <tr>
                        <td class="py-1 text-nowrap min-w-180">{{ translate('Sub Category Name') }}</td>
                        <td class="py-1 px-2">:</td>
                        <td class="py-1 text-dark fw-medium overflow-wrap-anywhere" data-detail="sub-category"></td>
                    </tr>
                @endif
                <tr>
                    <td class="py-1 text-nowrap min-w-180">{{ translate('Total Product') }}</td>
                    <td class="py-1 px-2">:</td>
                    <td class="py-1 text-dark fw-medium" data-detail="product-count"></td>
                </tr>
                @if ($categoryPosition == 0)
                    <tr>
                        <td class="py-1 text-nowrap min-w-180">{{ translate('Total Sub Category') }}</td>
                        <td class="py-1 px-2">:</td>
                        <td class="py-1 text-dark fw-medium" data-detail="sub-category-count"></td>
                    </tr>
                @endif
                @if ($categoryPosition != 2)
                    <tr>
                        <td class="py-1 text-nowrap min-w-180">{{ translate('Total Sub Sub Category') }}</td>
                        <td class="py-1 px-2">:</td>
                        <td class="py-1 text-dark fw-medium" data-detail="sub-sub-category-count"></td>
                    </tr>
                @endif
                <tr>
                    <td class="py-1 text-nowrap min-w-180">{{ translate('Priority') }}</td>
                    <td class="py-1 px-2">:</td>
                    <td class="py-1 text-dark fw-medium" data-detail="priority"></td>
                </tr>
                <tr>
                    <td class="py-1 text-nowrap min-w-180">{{ translate('Created Date') }}</td>
                    <td class="py-1 px-2">:</td>
                    <td class="py-1 text-dark fw-medium" data-detail="created-at"></td>
                </tr>
                <tr>
                    <td class="py-1 text-nowrap min-w-180">{{ translate('Last Modified Date') }}</td>
                    <td class="py-1 px-2">:</td>
                    <td class="py-1 text-dark fw-medium" data-detail="updated-at"></td>
                </tr>
                </tbody>
            </table>
        </div>

        <div class="p-12 p-sm-20 bg-section rounded">
            <h3 class="mb-3">{{ translate('Meta Title & Description') }}</h3>
            <h5 class="mb-2 overflow-wrap-anywhere d-none" data-detail="meta-title"></h5>
            <p class="mb-0 overflow-wrap-anywhere d-none" data-detail="meta-description"></p>
            <p class="mb-0 d-none" data-detail="meta-empty">{{ translate('N/A') }}</p>

            <div class="d-none" data-detail="meta-image-wrapper">
                <h3 class="mb-3 mt-20">{{ translate('Meta images') }}</h3>
                <div class="ratio-2-1 max-w-300 rounded overflow-hidden">
                    <img class="w-100 h-100 object-fit-cover" alt="" src="" data-detail="meta-image">
                </div>
            </div>
        </div>
    </div>

    <div class="offcanvas-footer shadow-popup">
        <div class="d-flex justify-content-center flex-wrap gap-3 bg-white px-3 py-2">
            <button type="button" class="btn btn-danger flex-grow-1" data-bs-dismiss="offcanvas"
                    data-detail="delete-button" data-offcanvas-proxy-target="">
                {{ translate('Delete') }}
            </button>
            <button type="button" class="btn btn-primary flex-grow-1" data-bs-dismiss="offcanvas"
                    data-detail="edit-button" data-offcanvas-proxy-target="">
                {{ translate('Edit Details') }}
            </button>
        </div>
    </div>
</div>

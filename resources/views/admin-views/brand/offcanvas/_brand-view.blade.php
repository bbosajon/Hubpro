<div class="offcanvas offcanvas-end" tabindex="-1" id="brandViewOffcanvas"
     aria-labelledby="brandViewOffcanvasLabel" style="--bs-offcanvas-width: 500px;"
     data-turn-on-text="{{ translate('Want to Turn ON') }}"
     data-turn-off-text="{{ translate('Want to Turn OFF') }}"
     data-status-text="{{ translate('Status') }}">
    <div class="offcanvas-header gap-3 justify-content-between bg-body">
        <h2 class="mb-0 flex-grow-1">
            {{ translate('Brand') }}
        </h2>
        <button type="button" class="btn btn-circle bg-white text-dark fs-10" style="--size: 1.5rem;" data-bs-dismiss="offcanvas" aria-label="Close">
            <i class="fi fi-rr-cross"></i>
        </button>
    </div>
    <div class="offcanvas-body">
        <div class="d-flex flex-column gap-20">
            <div class="d-flex justify-content-end align-items-center flex-wrap gap-3 p-12 p-sm-20 bg-section rounded">
                <label for="" class="form-label mb-0 flex-grow-1">
                    {{ translate('Action') }}
                    <span class="tooltip-icon"
                          data-bs-toggle="tooltip" data-bs-placement="top"
                          aria-label="{{ translate('Manage Brand status And deletion') }}"
                          data-bs-title="{{ translate('Manage Brand status And deletion') }}"
                    >
                        <i class="fi fi-sr-info"></i>
                    </span>
                </label>
                <button type="button" class="btn icon-btn btn-outline-danger bg-white border fs-18" style="--size: 40px;" title="{{ translate('Delete') }}"
                        data-bs-dismiss="offcanvas" data-detail="delete-button" data-brand-proxy-target="">
                    <i class="fi fi-sr-trash"></i>
                </button>
                <form action="{{ route('admin.retail.brand.status-update') }}" method="post"
                      id="brand-status-view-form" class="no-reload-form">
                    @csrf
                    <label
                        class="d-flex justify-content-between align-items-center gap-2 border rounded px-3 py-10 bg-white user-select-none">
                        <span class="fw-medium text-dark">{{ translate('Status') }}</span>
                        <input type="hidden" name="id" value="" data-detail="status-id">
                        <label class="switcher mx-auto" for="brand-status-view">
                            <input class="switcher_input custom-modal-plugin" type="checkbox"
                                   value="1" name="status"
                                   id="brand-status-view"
                                   data-detail="status-input"
                                   data-modal-type="input-change-form"
                                   data-reload="true"
                                   data-modal-form="#brand-status-view-form"
                                   data-on-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/brand-status-on.png') }}"
                                   data-off-image="{{ dynamicAsset(path: 'public/assets/new/back-end/img/modal/brand-status-off.png') }}"
                                   data-on-message="<p>{{ translate('Shows this brand on the website and app.') }}</p>"
                                   data-off-message="<p>{{ translate('Hides this brand on the website and app.') }}</p>"
                                   data-on-button-text="{{ translate('Turn On') }}"
                                   data-off-button-text="{{ translate('Turn Off') }}">
                            <span class="switcher_control"></span>
                        </label>
                    </label>
                </form>
            </div>

            <div class="p-12 p-sm-20 bg-section rounded">
                <div class="d-flex gap-2 mb-20">
                    <div class="avatar-50 d-flex align-items-center rounded overflow-hidden">
                        <img class="w-100 h-100 object-fit-cover" alt="" src="" data-detail="image">
                    </div>
                    <h3 class="fw-medium mb-0 mt-1" data-detail="name"></h3>
                </div>
                <table class="overflow-wrap-anywhere">
                    <tbody>
                        <tr class="d-none" data-detail="product-count-row">
                            <td class="p-2">{{ translate('Total Product') }}</td>
                            <td class="p-2">:</td>
                            <td class="p-2" data-detail="product-count"></td>
                        </tr>
                        <tr class="d-none" data-detail="alt-text-row">
                            <td class="p-2">{{ translate('Image alt text') }}</td>
                            <td class="p-2">:</td>
                            <td class="p-2" data-detail="alt-text"></td>
                        </tr>
                        <tr class="d-none" data-detail="created-at-row">
                            <td class="p-2">{{ translate('Created Date') }}</td>
                            <td class="p-2">:</td>
                            <td class="p-2" data-detail="created-at"></td>
                        </tr>
                        <tr class="d-none" data-detail="updated-at-row">
                            <td class="p-2">{{ translate('Last Modified Date') }}</td>
                            <td class="p-2">:</td>
                            <td class="p-2" data-detail="updated-at"></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="p-12 p-sm-20 bg-section rounded">
                <div class="mb-20">
                    <h3 class="text-capitalize fw-medium mb-2">
                        {{ translate('Meta title and description') }}
                    </h3>
                    <h4 class="fw-medium mb-1" data-detail="meta-title"
                        data-empty-text="{{ translate('No meta title set.') }}"></h4>
                    <p class="mb-0" data-detail="meta-description"
                       data-empty-text="{{ translate('No meta description set.') }}"></p>
                </div>
                <div>
                    <h3 class="fw-medium mb-2">{{ translate('Meta images') }}</h3>
                    <img class="img-fluid rounded h-100px w-200 object-fit-cover d-none" data-detail="meta-image" src="" alt="">
                    <p class="mb-0 text-muted" data-detail="meta-image-empty">{{ translate('No meta image uploaded.') }}</p>
                </div>
            </div>
        </div>
    </div>

    <div class="offcanvas-footer shadow-popup">
        <div class="d-flex justify-content-center flex-wrap gap-3 bg-white px-3 py-2">
            <button type="button" class="btn btn-secondary flex-grow-1" data-bs-dismiss="offcanvas">
                {{ translate('Cancel') }}
            </button>
            <button type="button" class="btn btn-primary flex-grow-1" data-bs-dismiss="offcanvas"
                    data-detail="edit-button" data-brand-proxy-target="">
                <span class="fs-12">{{ translate('Edit Details') }}</span>
            </button>
        </div>
    </div>
</div>

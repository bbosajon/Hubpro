<div class="modal fade" id="logoutModal" tabindex="-1" role="dialog" aria-labelledby="exampleModalLabel" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="exampleModalLabel">{{ translate('Ready to Leave') . '?' }}</h5>
                <button class="close" type="button" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">×</span>
                </button>
            </div>
            <div class="modal-body">
                {{ translate('Select Logout below if you are ready to end your current session') . '.' }}</div>
            <div class="modal-footer">
                <form action="{{ route('admin.logout') }}" method="post">
                    @csrf
                    <button class="btn btn-danger" type="button"
                        data-dismiss="modal">{{ translate('Cancel') }}</button>
                    <button class="btn btn--primary" type="submit">{{ translate('Logout') }}</button>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="popup-modal" tabindex="-1" aria-labelledby="new-order-alert-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered new-order-alert" role="document">
        <div class="modal-content">
            <button type="button" class="btn-close border-0 btn-circle bg-section2 shadow-none new-order-alert__close" data-bs-dismiss="modal"
                    aria-label="{{ translate('Close') }}"></button>
            <div class="modal-body new-order-alert__body">
                <div class="new-order-alert__icon">
                    <i class="fi fi-sr-shopping-cart-check"></i>
                    <span class="new-order-alert__count d-none" data-new-order-count></span>
                </div>
                <h4 class="new-order-alert__title" id="new-order-alert-title">{{ translate('New order received') }}</h4>
                <p class="new-order-alert__text">{{ translate('Review and confirm new orders to keep fulfilment on track.') }}</p>
                <div class="new-order-alert__actions">
                    <button type="button" class="btn btn-secondary ignore-check-order">
                        {{ translate('Ignore this now') }}
                    </button>
                    <button type="button" class="btn btn-primary check-order">
                        {{ translate('View orders') }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

@include('layouts.back-end.partials.advanced-search._modal', ['searchUrl' => route('admin.v2.advanced-search')])

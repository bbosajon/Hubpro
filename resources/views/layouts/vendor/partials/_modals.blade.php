<div class="modal fade" id="logoutModal" tabindex="-1" role="dialog" aria-labelledby="exampleModalLabel"
     aria-hidden="true">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="exampleModalLabel">{{translate('Ready to Leave').'?'}}</h5>
                <button class="close" type="button" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">×</span>
                </button>
            </div>
            <div class="modal-body">{{translate('Select Logout below if you are ready to end your current session').'.'}}</div>
            <div class="modal-footer">
                <button class="btn btn-secondary" type="button" data-dismiss="modal">{{translate('Cancel')}}</button>
                <a class="btn btn--primary" href="{{route('vendor.auth.logout')}}">{{translate('Logout')}}</a>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="popup-modal" tabindex="-1" aria-labelledby="new-order-alert-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered new-order-alert" role="document">
        <div class="modal-content">
            <button type="button" class="close new-order-alert__close" data-dismiss="modal"
                    aria-label="{{ translate('Close') }}">
                <span aria-hidden="true">&times;</span>
            </button>
            <div class="modal-body new-order-alert__body">
                <div class="new-order-alert__icon">
                    <i class="fi fi-sr-shopping-cart-check"></i>
                    <span class="new-order-alert__count d-none" data-new-order-count></span>
                </div>
                <h4 class="new-order-alert__title" id="new-order-alert-title">{{ translate('New order received') }}</h4>
                <p class="new-order-alert__text">{{ translate('Review and confirm new orders to keep fulfilment on track.') }}</p>
                <div class="new-order-alert__actions">
                    <button type="button" class="btn btn-outline-secondary ignore-check-order">
                        {{ translate('Ignore this now') }}
                    </button>
                    <button type="button" class="btn btn--primary check-order">
                        {{ translate('View orders') }}
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="NotificationModal" tabindex="-1" aria-labelledby="shiftNotificationModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content shadow-lg" id="NotificationModalContent">
        </div>
    </div>
</div>

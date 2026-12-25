<div class="modal fade out-of-stock-modal" id="out-of-stock-modal" tabindex="-1" aria-labelledby="out-of-stock-modal-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
            <button type="button" class="out-of-stock-modal__close" data-dismiss="modal" aria-label="{{ translate('Close') }}">
                <i class="czi-close"></i>
            </button>
            <div class="modal-body text-center">
                <div class="out-of-stock-modal__icon">
                    <img loading="lazy" decoding="async" src="{{ theme_asset(path: 'public/assets/front-end/img/icons/out-of-stock.png') }}" alt="{{ translate('Out of Stock') }}">
                </div>
                <h5 class="out-of-stock-modal__title" id="out-of-stock-modal-title">{{ translate('Unable to add to cart') }}</h5>
                <p class="out-of-stock-modal__message" id="out-of-stock-modal-message">{{ translate('Out of Stock') }}</p>
                <button type="button" class="btn btn--primary btn-block out-of-stock-modal__action" data-dismiss="modal">
                    {{ translate('Okay') }}
                </button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade out-of-stock-modal" id="login-alert-modal" tabindex="-1" aria-labelledby="login-alert-modal-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
            <button type="button" class="out-of-stock-modal__close" data-dismiss="modal" aria-label="{{ translate('Close') }}">
                <i class="czi-close"></i>
            </button>
            <div class="modal-body text-center">
                <div class="out-of-stock-modal__icon">
                    <img loading="lazy" decoding="async" src="{{ theme_asset(path: 'public/assets/front-end/img/icons/locked-icon.svg') }}" alt="{{ translate('Sign In') }}">
                </div>
                <h5 class="out-of-stock-modal__title" id="login-alert-modal-title">{{ translate('Sign In') }}</h5>
                <p class="out-of-stock-modal__message">{{ translate('You need to sign in to view this feature') }}</p>
                <div class="d-flex gap-3 justify-content-center">
                    <button type="button" class="btn btn-soft-secondary bg-secondary __rounded-10" data-dismiss="modal">
                        {{ translate('Cancel') }}
                    </button>
                    <a href="{{ route('customer.auth.login') }}" class="btn btn--primary __rounded-10">
                        {{ translate('Sign In') }}
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

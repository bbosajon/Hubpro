<div class="modal fade" id="{{ $rejectModalId }}">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form action="{{ $rejectAction }}" method="post" id="{{ $rejectModalId }}-form">
                @csrf
                <div class="modal-body">
                    <div class="text-center">
                        <img class="mb-3" src="{{ dynamicAsset(path: 'public/assets/new/back-end/img/refund-reject.png') }}" alt="{{ translate('Reject payment') }}">
                        <h4 class="mb-4 mx-auto max-w-283">{{ translate('Rejection note') }}</h4>
                    </div>
                    <textarea class="form-control text-area-max-min" name="rejection_note" rows="3" maxlength="500"
                              placeholder="{{ translate('Write why this payment is rejected') }}"></textarea>
                    <div class="d-flex flex-wrap justify-content-end gap-3 mt-3">
                        <button type="button" class="btn btn-secondary px-3" data-bs-dismiss="modal">{{ translate('Close') }}</button>
                        <button type="button" class="btn btn-primary form-submit"
                                data-form-id="{{ $rejectModalId }}-form"
                                data-message="{{ translate('Want to reject this commission due payment').'?' }}">
                            {{ translate('Submit') }}
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

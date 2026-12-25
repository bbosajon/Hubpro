@php($modalSuffix = isset($refund) ? '-'.$refund['id'] : '')
<div class="modal fade" id="approveModal{{ $modalSuffix }}" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="--bs-modal-width: 500px;">
        <div class="modal-content">
            <form action="{{ route('admin.retail.refund-section.refund.refund-status-update') }}" method="post"
                  id="submit-approve-form{{ $modalSuffix }}">
                @csrf
                <input type="hidden" name="id" value="{{ $refund['id'] ?? '' }}">
                <input type="hidden" name="refund_status" value="approved">
                <div class="modal-header border-0 p-2 d-flex justify-content-end">
                    <button type="button" class="btn btn-circle border-0 fs-12 text-body bg-section2 shadow-none"
                            style="--size: 2rem;" data-bs-dismiss="modal" aria-label="{{ translate('Close') }}">
                        <i class="fi fi-sr-cross d-flex"></i>
                    </button>
                </div>
                <div class="modal-body py-0">
                    <div class="text-center mb-20">
                        <img class="mb-20" width="60"
                             src="{{ dynamicAsset(path: 'public/assets/new/back-end/img/refund-approve.png') }}"
                             alt="{{ translate('Refund approve') }}">
                        <h4 class="fs-18 mb-0 mx-auto px-0 px-sm-4">
                            {{ translate('Want to approve this refund request').'?' }}
                        </h4>
                    </div>
                    <div class="bg-section rounded-10 p-3">
                        <label class="form-label mb-2" for="approved-note{{ $modalSuffix }}">
                            {{ translate('Approval Note') }}
                        </label>
                        <textarea class="form-control text-area-max-min" id="approved-note{{ $modalSuffix }}"
                                  name="approved_note" rows="3"
                                  placeholder="{{ translate('Please write the approve reason').'...' }}"></textarea>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-30">
                    <div class="d-flex flex-wrap justify-content-end gap-3">
                        <button type="button" class="btn btn-secondary px-4"
                                data-bs-dismiss="modal">{{ translate('Close') }}</button>
                        <button type="button" class="btn btn-primary px-4 form-submit"
                                data-form-id="submit-approve-form{{ $modalSuffix }}"
                                data-message="{{ translate('Want to approve this refund request').'?' }}"
                                data-redirect-route="{{ isset($refund) ? route('admin.retail.refund-section.refund.list', ['status' => $refund['status']]) : '' }}">
                            {{ translate('Approve') }}
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

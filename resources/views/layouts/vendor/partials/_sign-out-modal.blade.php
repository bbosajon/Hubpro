<div class="modal fade" id="sign-out-modal" tabindex="-1" aria-labelledby="toggle-modal" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow-lg">
            <div class="modal-header border-0 pb-0 d-flex justify-content-end">
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><i class="tio-clear"></i></button>
            </div>
            <div class="modal-body px-4 px-sm-5 pt-0 pb-sm-5">
                <div class="d-flex flex-column align-items-center text-center gap-2 mb-2">
                    <div class="toggle-modal-img-box d-flex flex-column justify-content-center align-items-center mb-3 position-relative">
                        <img src="{{dynamicAsset('public/assets/back-end/img/sign-out.png')}}" class="status-icon"  alt="" width="60"/>
                    </div>
                    <h5 class="modal-title mb-2">{{translate('Do you want to logout').'?'}} </h5>
                </div>
                <div class="d-flex justify-content-center gap-3">
                    <form action="{{route('vendor.auth.logout')}}" method="post">
                        @csrf
                        <button type="submit" class="btn btn--primary min-w-120">{{translate('Yes')}}</button>
                    </form>
                    <button type="button" class="btn btn-danger-light min-w-120" data-dismiss="modal">{{ translate('Cancel') }}</button>
                </div>
            </div>
        </div>
    </div>
</div>

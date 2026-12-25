<span id="get-categories"
      data-search-url="{{ $moveTargetSearchUrl }}"></span>

<div class="modal fade" id="select-category-modal" tabindex="-1" aria-labelledby="toggle-modal" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content shadow-lg">
            <div class="modal-header border-0 pb-0 d-flex justify-content-end">
                <button type="button" class="btn-close border-0 btn-circle bg-section2 shadow-none"
                        data-bs-dismiss="modal" aria-label="Close"><i
                        class="tio-clear"></i></button>
            </div>
            <div class="modal-body px-4 px-sm-5 pt-0 pb-sm-5">
                <div class="d-flex flex-column align-items-center text-center gap-2 mb-2">
                    <div
                        class="toggle-modal-img-box d-flex flex-column justify-content-center align-items-center mb-3 position-relative">
                        <img src="{{dynamicAsset('public/assets/new/back-end/img/icons/info.svg')}}" alt=""
                             width="90"/>
                    </div>
                    <h5 class="modal-title mb-2 category-title-message category-title-message"></h5>
                </div>
                <form action="{{ $deleteRoute }}" method="post"
                      class="product-category-update-form-submit">
                    @csrf
                    <input name="id" hidden="">
                    <div class="d-flex flex-column gap-2 mb-3">
                        <label class="title-color"
                               for="exampleFormControlSelect1">{{ $selectLabel }}
                            <span class="text-danger">*</span>
                        </label>
                        <select name="category_id" class="form-control js-select2-custom category-option" required>
                        </select>
                    </div>
                    <div class="d-flex justify-content-center gap-3">
                        <button type="submit" class="btn btn-primary min-w-120">{{translate('Update')}}</button>
                        <button type="button" class="btn btn-danger min-w-120" data-bs-dismiss="modal">
                            {{ translate('Cancel') }}
                        </button>
                    </div>
                </form>
            </div>

        </div>
    </div>
</div>

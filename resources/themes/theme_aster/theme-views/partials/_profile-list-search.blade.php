<form action="{{ $searchAction }}" method="GET" class="mt-3" role="search">
    <div class="search-box search-box-2 position-relative">
        <div class="d-flex">
            <div class="select-wrap focus-border border border-end-logical-0 d-flex align-items-center">
                <input type="search" class="form-control border-0 focus-input" autocomplete="off"
                       name="{{ $searchName }}" value="{{ $searchValue }}" maxlength="255"
                       placeholder="{{ translate('Search products') }}" aria-label="{{ translate('Search products') }}">
            </div>
            <button type="submit" class="btn btn-primary" aria-label="{{ translate('Search') }}">
                <i class="bi bi-search"></i>
            </button>
        </div>
    </div>
</form>

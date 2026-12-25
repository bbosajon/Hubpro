<div class="row mb-3">
    <div class="col-md-8 col-lg-6">
        <form action="{{ $searchAction }}" method="GET" class="catalog-search" role="search">
            <i class="czi-search catalog-search__icon"></i>
            <input class="form-control catalog-search__input" type="search" autocomplete="off"
                   name="{{ $searchName }}" value="{{ $searchValue }}" maxlength="255"
                   placeholder="{{ translate('Search products') }}" aria-label="{{ translate('Search products') }}">
            <button type="submit" class="catalog-search__submit">{{ translate('Search') }}</button>
        </form>
    </div>
</div>

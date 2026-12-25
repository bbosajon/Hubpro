<div class="d-flex align-items-center justify-content-between gap-1 {{ $isLeaf ? '' : 'category-header' }} {{ ! $isLeaf && $isChecked ? 'active' : '' }}">
    <div class="d-flex gap-2">
        <input class="form-check-input checkbox--input mt-0" type="checkbox"
               id="filter-category-id-{{ $categoryId }}"
               name="{{ $inputName }}" value="{{ $categoryId }}"
            {{ $isChecked ? 'checked' : '' }}>
        <label class="form-check-label text-dark fs-12 cursor-pointer line-1" for="filter-category-id-{{ $categoryId }}" data-category-name>
            {{ $categoryName }}
        </label>
    </div>
    @if($hasChildren)
        <label for="filter-category-id-{{ $categoryId }}" class="arrow-icon fs-20 lh-1 cursor-pointer" data-category-arrow>
            <i class="fi fi-rr-angle-small-right d-flex"></i>
        </label>
    @endif
</div>

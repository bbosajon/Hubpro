@php($metaImagePath = $category?->seo?->image_full_url['path'] ?? null)
<a class="btn btn-outline-success icon-btn category-details-trigger" title="{{ translate('View') }}"
   data-bs-toggle="offcanvas" href="#categoryDetailsOffcanvas"
   data-category-id="{{ $category['id'] }}"
   data-name="{{ $category['name'] }}"
   @if ($category->position == 0 || ($category->position == 1 && theme_root_path() == 'theme_aster'))
       data-icon="{{ getStorageImages(path: $category->icon_full_url, type: 'backend-category') }}"
   @endif
   @if ($category->position == 1)
       data-main-category="{{ $category?->parent?->name ?? translate('Not found') }}"
   @endif
   @if ($category->position == 2)
       data-main-category="{{ $category?->parent?->parent?->name ?? translate('Not found') }}"
       data-sub-category="{{ $category?->parent?->name ?? translate('Not found') }}"
   @endif
   data-product-count="{{ $category->product_count }}"
   @if ($category->position == 0)
       data-sub-category-count="{{ $category->sub_category_count }}"
   @endif
   @if ($category->position != 2)
       data-sub-sub-category-count="{{ $category->sub_sub_category_count }}"
   @endif
   data-priority="{{ $category['priority'] }}"
   data-created-at="{{ $category->created_at?->format('d M, Y | g:i A') }}"
   data-updated-at="{{ $category->updated_at?->format('d M, Y | g:i A') }}"
   data-meta-title="{{ $category?->seo?->title }}"
   data-meta-description="{{ $category?->seo?->description }}"
   @if ($metaImagePath)
       data-meta-image="{{ getStorageImages(path: $category->seo->image_full_url, type: 'backend-banner') }}"
   @endif>
    <i class="fi fi-sr-eye"></i>
</a>

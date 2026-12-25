<div class="">
    <h6 class="mb-3">{{translate('Categories')}}</h6>

    <div class="products_aside_categories products-aside-categories-list" data-children-url="{{ $categoryChildrenUrl }}">
        <ul class="common-nav flex-column nav flex-nowrap custom_common_nav pe-1">
            @foreach($productCategories as $category)
                <li class="categories-form-check" data-category-id="{{ $category['id'] }}">
                    <div class="d-flex justify-content-between align-items-center categories-form-check-inner">
                        <label class="custom-checkbox d-flex gap-2 align-items-center">
                            <input type="checkbox" name="category_ids[]" value="{{ $category['id'] }}" class="real-time-action-update category_class_for_tag_{{ $category['id'] }}"
                                {{ $category['is_checked'] ? 'checked' : '' }}>
                            <span class="line-clamp-2">{{$category['name']}}</span>
                        </label>
                        <div class="badge bg-badge rounded-pill text-dark">
                            {{ $category['count'] ?? 0 }}
                        </div>
                    </div>

                    @if ($category['has_children'])
                        <ul class="sub_menu categories-form-subgroup" data-children-loaded="{{ $category['is_children_loaded'] ? 1 : 0 }}">
                            @if ($category['is_children_loaded'])
                                @include('theme-views.product.partials._filter-category-children', [
                                    'categoryNodes' => $category['childes'],
                                    'categoryDepth' => 1,
                                ])
                            @endif
                        </ul>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>

    @if ($productCategories->count() > 10)
        <div class="d-flex justify-content-center">
            <button
                class="btn-link text-primary btn_products_aside_categories">{{translate('More categories').'...'}}
            </button>
        </div>
    @endif
</div>

@foreach($categoryNodes as $categoryNode)
    @if ($categoryNode['depth'] === 1)
        <li class="categories-form-check" data-category-id="{{ $categoryNode['id'] }}">
            <div class="d-flex justify-content-between align-items-center categories-form-check-inner">
                <label class="custom-checkbox d-flex gap-2 align-items-center">
                    <input type="checkbox" name="sub_category_ids[]" value="{{ $categoryNode['id'] }}" class="real-time-action-update"
                        {{ $categoryNode['is_checked'] ? 'checked' : '' }}>
                    <span class="line-clamp-2">{{ $categoryNode['name'] }}</span>
                </label>
                <div class="badge bg-badge rounded-pill text-dark">
                    {{ $categoryNode['count'] ?? 0 }}
                </div>
            </div>

            @if ($categoryNode['has_children'])
                <ul class="sub_menu categories-form-subgroup" data-children-loaded="{{ $categoryNode['is_children_loaded'] ? 1 : 0 }}">
                    @if ($categoryNode['is_children_loaded'])
                        @include('theme-views.product.partials._filter-category-children', [
                            'categoryNodes' => $categoryNode['childes'],
                            'categoryDepth' => 2,
                        ])
                    @endif
                </ul>
            @endif
        </li>
    @else
        <li class="categories-form-check">
            <div class="d-flex justify-content-between align-items-center categories-form-check-inner">
                <label class="custom-checkbox">
                    <input type="checkbox" name="sub_sub_category_ids[]" value="{{ $categoryNode['id'] }}" class="real-time-action-update"
                        {{ $categoryNode['is_checked'] ? 'checked' : '' }}>
                    <span class="line-clamp-2">{{ $categoryNode['name'] }}</span>
                </label>
                <div class="badge bg-badge rounded-pill text-dark">
                    {{ $categoryNode['count'] ?? 0 }}
                </div>
            </div>
        </li>
    @endif
@endforeach

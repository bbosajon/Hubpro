<div>
    <h6 class="font-semibold fs-13 mb-3">{{ translate('Categories') }}</h6>
    <div class="accordion mt-n1 product-categories-list" id="shop-categories" data-children-url="{{ $categoryChildrenUrl }}">
        @foreach($productCategories as $category)
            <div class="menu--caret-accordion {{ $category['is_open'] ? 'open' : '' }}" data-category-id="{{ $category['id'] }}">
                <div class="card-header flex-between">
                    <div>
                        <label class="for-hover-label cursor-pointer get-view-by-onclick d-flex gap-10px align-items-center {{ $category['is_active'] ? 'text-primary' : '' }}"
                               data-link="{{ $category['link'] }}">
                            <img loading="lazy" decoding="async" width="20" class="aspect-1 rounded-circle object-cover" src="{{ getStorageImages(path: $category['icon_full_url'], type: 'category') }}" alt="{{ $category['name'] }}">
                            <span class="line--limit-2">
                                {{$category['name']}}
                            </span>
                        </label>
                    </div>
                    <div class="px-2 cursor-pointer menu--caret">
                        <strong class="pull-right for-brand-hover">
                            @if($category['has_children'])
                                <i class="tio-next-ui fs-13"></i>
                            @endif
                        </strong>
                    </div>
                </div>
                <div class="card-body p-0 ms-2 {{ $category['is_open'] ? '' : 'd--none' }}"
                    id="collapse-{{$category['id']}}" data-children-loaded="{{ $category['is_children_loaded'] || ! $category['has_children'] ? 1 : 0 }}">
                    @if($category['is_children_loaded'])
                        @include('web-views.products.partials._filter-category-children', [
                            'categoryNodes' => $category['childes'],
                            'categoryDepth' => 1,
                        ])
                    @endif
                </div>
            </div>
        @endforeach
    </div>
</div>

@foreach($categoryNodes as $categoryNode)
    @if($categoryNode['depth'] === 1)
        <div class="menu--caret-accordion {{ $categoryNode['is_open'] ? 'open' : '' }}" data-category-id="{{ $categoryNode['id'] }}">
            <div class="for-hover-label card-header flex-between">
                <div>
                    <label class="cursor-pointer get-view-by-onclick {{ $categoryNode['is_active'] ? 'text-primary' : '' }}"
                           data-link="{{ $categoryNode['link'] }}">
                        {{ $categoryNode['name'] }}
                    </label>
                </div>
                <div class="px-2 cursor-pointer menu--caret">
                    <strong class="pull-right">
                        @if($categoryNode['has_children'])
                            <i class="tio-next-ui fs-13"></i>
                        @endif
                    </strong>
                </div>
            </div>
            <div
                class="card-body p-0 ms-2 {{ $categoryNode['is_open'] ? '' : 'd--none' }}"
                id="collapse-{{ $categoryNode['id'] }}" data-children-loaded="{{ $categoryNode['is_children_loaded'] || ! $categoryNode['has_children'] ? 1 : 0 }}">
                @if($categoryNode['is_children_loaded'])
                    @include('web-views.products.partials._filter-category-children', [
                        'categoryNodes' => $categoryNode['childes'],
                        'categoryDepth' => 2,
                    ])
                @endif
            </div>
        </div>
    @else
        <div class="card-header">
            <label
                class="for-hover-label d-block cursor-pointer text-left get-view-by-onclick {{ $categoryNode['is_active'] ? 'text-primary' : '' }}"
                data-link="{{ $categoryNode['link'] }}">
                {{ $categoryNode['name'] }}
            </label>
        </div>
    @endif
@endforeach

@foreach($category['childes'] as $subCategory)
    <li class="{{ $subCategory->childes->count()>0 ? 'menu-item-has-children' : '' }}">
        <a href="{{ route('category-products', ['slug' => $subCategory['slug']]) }}">
            {{ $subCategory['name'] }}
        </a>
        @if($subCategory->childes->count()>0)
            <ul class="sub-menu">
                @foreach($subCategory['childes'] as $subSubCategory)
                    <li>
                        <a href="{{ route('category-products', ['slug' => $subSubCategory['slug']]) }}">
                            {{ $subSubCategory['name'] }}
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif
    </li>
@endforeach

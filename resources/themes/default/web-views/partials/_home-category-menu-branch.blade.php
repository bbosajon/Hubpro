@foreach ($category->childes as $sub_category)
    <div class="mega_menu_inner">
        <h6><a href="{{ route('category-products', ['slug' => $sub_category['slug']]) }}">{{$sub_category->name}}</a></h6>
        @if ($sub_category->childes->count() >0)
            @foreach ($sub_category->childes as $sub_sub_category)
                <div>
                    <a href="{{ route('category-products', ['slug' => $sub_sub_category['slug']]) }}">
                        {{ $sub_sub_category->name }}
                    </a>
                </div>
            @endforeach
        @endif
    </div>
@endforeach

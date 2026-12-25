@foreach($optionRows as $optionRow)
    <ul class="brand mt-2 p-0 for-brand-hover {{ session('direction') === "rtl" ? 'mr-2' : ''}}" id="brand" data-option-id="{{ $optionRow['id'] }}">
        <li class="flex-between get-view-by-onclick cursor-pointer {{ $optionRow['is_padded'] ? 'pe-2' : '' }} {{ $optionRow['is_active'] ? 'text-primary' : '' }}"
            data-link="{{ $optionRow['link'] }}">
            <div class="text-start">
                {{ $optionRow['name'] }}
            </div>
            <div class="__brands-cate-badge">
                <span>
                    {{ $optionRow['count'] }}
                </span>
            </div>
        </li>
    </ul>
@endforeach

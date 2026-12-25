@foreach($optionRows as $optionRow)
    <li class="overflow-hidden w-100" data-option-id="{{ $optionRow['id'] }}">
        <div class="flex-between-gap-3 align-items-center">
            <div class="custom-checkbox w-75">
                <label class="d-flex gap-2 align-items-center">
                    <input type="checkbox" name="brand_ids[]" value="{{ $optionRow['id'] }}" class="real-time-action-update brand_class_for_tag_{{ $optionRow['id'] }}"
                    {{ $optionRow['is_checked'] ? 'checked' : '' }}>
                    <span class="text-truncate">{{ $optionRow['name'] }}</span>
                </label>
            </div>
            <span class="badge bg-badge rounded-pill text-dark">{{ $optionRow['count'] }}</span>
        </div>
    </li>
@endforeach

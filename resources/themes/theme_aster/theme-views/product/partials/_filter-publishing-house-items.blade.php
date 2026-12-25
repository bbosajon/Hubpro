@foreach($optionRows as $optionRow)
    <li data-option-id="{{ $optionRow['id'] }}">
        <div class="flex-between-gap-3 align-items-center">
            <label class="custom-checkbox">
                <input type="checkbox" name="publishing_house_ids[]" value="{{ $optionRow['id'] }}" class="real-time-action-update publishing_house_class_for_tag_{{ $optionRow['id'] }}"
                    {{ $optionRow['is_checked'] ? 'checked' : '' }}>
                <span>{{ $optionRow['name'] }}</span>
            </label>
            <span class="badge bg-badge rounded-pill text-dark">
                {{ $optionRow['count'] }}
            </span>
        </div>
    </li>
@endforeach

<div class="bo-panel bo-tax-top">
    <h3 class="bo-panel__title mb-1">{{ $title }}</h3>
    <div class="bo-bar__meta mb-3">{{ translate('Tax collected on delivered orders') }}</div>
    @if(count($rows))
        <div class="bo-tax-top__rows">
            @foreach($rows as $row)
                <div class="bo-tax-top__row">
                    <img class="bo-tax-top__image" src="{{ getStorageImages(path: $row['image'], type: $imageType) }}" width="36" height="36" alt="" loading="lazy">
                    <span class="bo-tax-top__name" title="{{ $row['name'] }}">{{ $row['name'] }}</span>
                    <span class="bo-tax-top__value" title="{{ $row['full_value'] }}">{{ $row['value'] }}</span>
                </div>
            @endforeach
        </div>
    @else
        <div class="bo-empty">{{ translate('No tax collected in this period') }}</div>
    @endif
</div>

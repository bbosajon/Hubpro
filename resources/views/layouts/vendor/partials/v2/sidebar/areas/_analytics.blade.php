@php
    use App\Utils\AnalyticsMenu;
@endphp

@foreach (AnalyticsMenu::sections(panel: AnalyticsMenu::PANEL_VENDOR) as $v2AnalyticsSection)
    @if (businessModuleSectionVisible($v2AnalyticsSection['key']))
        <div class="v2-ctx-section {{ ($v2DefaultSection ?? 'home') === $v2AnalyticsSection['key'] ? 'v2-is-on' : '' }}" data-section="{{ $v2AnalyticsSection['key'] }}">
            <div class="v2-ctx-head"><div class="v2-ctx-title">{{ translate($v2AnalyticsSection['title']) }}</div></div>
            <div class="v2-ctx-group v2-is-pinned" style="display:none;">
                <div class="v2-ctx-group-head"><span>{{ translate('Pinned') }}</span></div>
                <div class="v2-ctx-group-body"></div>
            </div>

            <div class="v2-ctx-group">
                @foreach ($v2AnalyticsSection['items'] as $v2AnalyticsItem)
                    <a class="v2-nav-item {{ Request::is(...$v2AnalyticsItem['patterns']) ? 'v2-is-active' : '' }}" data-item="v-{{ $v2AnalyticsItem['key'] }}" href="{{ $v2AnalyticsItem['url'] }}">
                        <span class="v2-nav-btn"><span class="v2-nav-label">{{ translate($v2AnalyticsItem['label']) }}</span></span>
                        <div class="v2-nav-right"><button class="v2-pin-btn" type="button" data-pin="v-{{ $v2AnalyticsItem['key'] }}" aria-label="Pin"></button></div>
                    </a>
                @endforeach
            </div>
        </div>
    @endif
@endforeach

@php
    use App\Utils\AnalyticsMenu;
    use App\Utils\Helpers;
    $v2AnalyticsSections = AnalyticsMenu::sections();
@endphp

@foreach ($v2AnalyticsSections as $v2AnalyticsSection)
    @if (Helpers::module_permission_check(...(array) $v2AnalyticsSection['permission']) && businessModuleSectionVisible($v2AnalyticsSection['key']))
        <div class="v2-ctx-section {{ ($v2DefaultSection ?? 'home') === $v2AnalyticsSection['key'] ? 'v2-is-on' : '' }}" data-section="{{ $v2AnalyticsSection['key'] }}">
            <div class="v2-ctx-head"><div class="v2-ctx-title">{{ translate($v2AnalyticsSection['title']) }}</div></div>
            <div class="v2-ctx-group v2-is-pinned" style="display:none;">
                <div class="v2-ctx-group-head"><span>{{ translate('Pinned') }}</span></div>
                <div class="v2-ctx-group-body"></div>
            </div>

            <div class="v2-ctx-group">
                @foreach ($v2AnalyticsSection['items'] as $v2AnalyticsItem)
                    @if ($v2AnalyticsItem['children'])
                        <div class="v2-nav-item v2-has-children {{ Request::is(...$v2AnalyticsItem['patterns']) ? 'v2-is-active' : '' }}" data-item="{{ $v2AnalyticsItem['key'] }}">
                            <a class="v2-nav-btn" href="{{ $v2AnalyticsItem['url'] }}">
                                <span class="v2-nav-label">{{ translate($v2AnalyticsItem['label']) }}</span>
                            </a>
                            <div class="v2-nav-right">
                                <button class="v2-pin-btn" type="button" data-pin="{{ $v2AnalyticsItem['key'] }}" aria-label="Pin"></button>
                                <span class="v2-nav-chev">
                                    <svg width="10" height="10" viewBox="0 0 20 20" fill="none" stroke="currentColor"
                                         stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m7.5 5 5 5-5 5"/></svg>
                                </span>
                            </div>
                        </div>
                        <div class="v2-nav-children v2-is-collapsed" data-children-for="{{ $v2AnalyticsItem['key'] }}">
                            @foreach ($v2AnalyticsItem['children'] as $v2AnalyticsChild)
                                <a class="v2-nav-child {{ Request::is(...$v2AnalyticsChild['patterns']) ? 'v2-is-on' : '' }}" href="{{ $v2AnalyticsChild['url'] }}">
                                    <span class="v2-nav-child-dot" data-tone="{{ $v2AnalyticsChild['tone'] }}"></span>
                                    <span class="v2-nav-child-label">{{ translate($v2AnalyticsChild['label']) }}</span>
                                </a>
                            @endforeach
                        </div>
                    @else
                        <a class="v2-nav-item {{ Request::is(...$v2AnalyticsItem['patterns']) ? 'v2-is-active' : '' }}" data-item="{{ $v2AnalyticsItem['key'] }}" href="{{ $v2AnalyticsItem['url'] }}">
                            <span class="v2-nav-btn"><span class="v2-nav-label">{{ translate($v2AnalyticsItem['label']) }}</span></span>
                            <div class="v2-nav-right"><button class="v2-pin-btn" type="button" data-pin="{{ $v2AnalyticsItem['key'] }}" aria-label="Pin"></button></div>
                        </a>
                    @endif
                @endforeach
            </div>
        </div>
    @endif
@endforeach

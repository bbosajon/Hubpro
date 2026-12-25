@php
    use App\Utils\AnalyticsMenu;
    use App\Utils\Helpers;
@endphp

@foreach (AnalyticsMenu::sections() as $v2AnalyticsSection)
    @if (Helpers::module_permission_check(...(array) $v2AnalyticsSection['permission']) && businessModuleSectionVisible($v2AnalyticsSection['key']))
        <button class="v2-rail-btn" type="button" data-section="{{ $v2AnalyticsSection['key'] }}" data-label="{{ translate($v2AnalyticsSection['title']) }}" aria-label="{{ translate($v2AnalyticsSection['title']) }}">
            @switch($v2AnalyticsSection['key'])
                @case(AnalyticsMenu::SECTION_OVERVIEW)
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/></svg>
                    @break
                @case(AnalyticsMenu::SECTION_SALES)
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 17l6-6 4 4 8-8"/><path d="M14 7h7v7"/></svg>
                    @break
                @case(AnalyticsMenu::SECTION_PEOPLE)
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="9" cy="8" r="3.5"/><path d="M2.5 20a6.5 6.5 0 0 1 13 0"/><path d="M16 4.5a3.5 3.5 0 0 1 0 7M18.5 20a6.5 6.5 0 0 0-3-5.5"/></svg>
                    @break
                @case(AnalyticsMenu::SECTION_FINANCE)
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="8"/><path d="M12 8v8M9.5 10h4a1.5 1.5 0 0 1 0 3h-3a1.5 1.5 0 0 0 0 3h4"/></svg>
                    @break
                @case(AnalyticsMenu::SECTION_MARKETING)
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 11v2a1 1 0 0 0 1 1h3l6 4V6L7 10H4a1 1 0 0 0-1 1Z"/><path d="M17 9a4 4 0 0 1 0 6"/></svg>
                    @break
                @default
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 4h12v16l-3-2-3 2-3-2-3 2V4Z"/><path d="M9.5 14.5l5-5"/><circle cx="9.75" cy="9.75" r=".75" fill="currentColor"/><circle cx="14.25" cy="14.25" r=".75" fill="currentColor"/></svg>
            @endswitch
        </button>
    @endif
@endforeach

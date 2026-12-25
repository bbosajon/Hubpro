<aside class="v2-rail">
    <div class="v2-rail-items">
        @includeFirst([
            'layouts.admin.partials.v2.rail.areas._'.activeAdminArea()->key,
            'layouts.admin.partials.v2.rail.areas._retail',
        ])
    </div>

    @if ($setupGuide['show'])
        <div class="v2-rail-foot">
            <button type="button" class="v2-rail-setup"
                    data-v2-setup-trigger
                    data-label="{{ translate('Setup Guide') }} · {{ $setupGuide['percent'] }}%"
                    aria-label="{{ translate('Setup Guide') }}">
                <img src="{{ dynamicAsset(path: 'public/assets/new/back-end/img/setup_guide.png') }}" alt="">
                <span class="v2-rail-setup-badge">{{ $setupGuide['percent'] }}%</span>
            </button>
        </div>
    @endif

    <div class="v2-rail-account">
        @include('layouts.admin.partials.v2._profile-menu')
    </div>
</aside>

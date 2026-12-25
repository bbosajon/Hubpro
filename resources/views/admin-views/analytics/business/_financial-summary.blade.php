<div class="bo-section-head">
    <div class="bo-section-label mb-0">{{ translate('Financial summary') }}</div>
    <a href="{{ route('admin.analytics.financial-overview') }}" class="bo-section-link">{{ translate('Financial overview') }} <i class="fi fi-rr-arrow-small-right"></i></a>
</div>
<div class="bo-card bo-financial">
    @foreach($financial as $row)
        <div class="bo-financial__row bo-financial__row--{{ $row['key'] }}">
            <div>
                <div class="bo-financial__label"><span class="bo-dot bo-dot--{{ $row['key'] }}"></span>{{ $row['label'] }}</div>
                <div class="bo-financial__value {{ $row['is_negative'] ? 'bo-negative' : '' }}" title="{{ $row['full_value'] }}">{{ $row['value'] }}</div>
            </div>
            <div class="bo-financial__previous">
                <div>
                    <div class="bo-financial__previous-label">{{ translate('Prev. period') }}</div>
                    <div class="bo-financial__previous-value" title="{{ $row['full_previous'] }}">{{ $row['previous'] }}</div>
                </div>
                @include('admin-views.analytics.partials._growth-badge', ['growth' => $row['growth']])
            </div>
        </div>
    @endforeach
    @if($moneyScopeNote)
        <div class="bo-bar__meta">{{ $moneyScopeNote }}</div>
    @endif
</div>

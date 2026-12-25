<div class="bo-section-label mb-1">{{ translate('User base') }}</div>
<div class="bo-section-caption">{{ $hasDeliverymen ? translate('Customers, vendors and deliverymen together') : translate('Customers and vendors together') }}</div>
<div class="bo-kpis bo-kpis--4 mb-4">
    <div class="bo-kpi">
        <div class="bo-kpi__label">{{ translate('Total users') }}</div>
        <div class="bo-kpi__value">{{ $userBase['total'] }}</div>
        <div class="bo-kpi__compare">
            @include('admin-views.analytics.partials._growth-badge', ['growth' => $userBase['total_growth']])
            <span>{{ translate('Vs previous period') }}</span>
        </div>
        <div class="bo-portfolio__split">
            <div><span class="bo-bar__meta">{{ translate('Active') }}</span><strong title="{{ $userBase['active_title'] }}">{{ $userBase['active'] }}</strong></div>
            <div><span class="bo-bar__meta">{{ translate('Inactive') }}</span><strong title="{{ $userBase['inactive_value'] }}">{{ $userBase['inactive'] }}</strong></div>
        </div>
    </div>
    <div class="bo-kpi">
        <div class="bo-kpi__label">{{ translate('New users') }}</div>
        <div class="bo-kpi__value bo-kpi__value--md">{{ $userBase['new'] }}</div>
        <div class="bo-kpi__compare">
            @include('admin-views.analytics.partials._growth-badge', ['growth' => $userBase['new_growth']])
            <span>{{ translate('Vs previous period') }}</span>
        </div>
        <div class="bo-kpi__note">{{ translate('Joined this period') }}</div>
    </div>
    <div class="bo-kpi bo-tint-good" title="{{ $hasDeliverymen ? translate('Customers who ordered, vendors who sold and deliverymen who delivered in this period') : translate('Customers who ordered or bid and vendors who sold in this period') }}">
        <div class="bo-kpi__label bo-text-good">{{ translate('Active users') }}</div>
        <div class="bo-kpi__value bo-kpi__value--md bo-text-good">{{ $userBase['active_value'] }}</div>
        <div class="bo-kpi__compare">
            @include('admin-views.analytics.partials._growth-badge', ['growth' => $userBase['active_growth']])
            <span>{{ translate('Vs previous period') }}</span>
        </div>
        <div class="bo-bar__track mt-auto"><div class="bo-bar__fill bo-bar__fill--good" style="width: {{ $userBase['active_share'] }}%"></div></div>
    </div>
    <div class="bo-kpi bo-tint-violet">
        <div class="bo-kpi__label bo-text-violet">{{ translate('User growth') }}</div>
        <div class="bo-kpi__value bo-kpi__value--md bo-text-violet">{{ $userBase['growth'] }}</div>
        <div class="bo-bar__meta bo-text-violet">{{ $userBase['growth_note'] }}</div>
        <div class="bo-kpi__note">{{ translate('Vs previous period') }}</div>
    </div>
</div>

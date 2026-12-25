<div class="bo-panel bo-vendor-tax__details">
    <div class="bo-panel__head">
        <div>
            <h3 class="bo-vendor-tax__details-title">{{ translate('Order wise tax') }}</h3>
            <div class="bo-section-caption mb-0 mt-0">{{ (isSingularCount(number_format($orders->total())) ? translate(':count order with tax', ['count' => number_format($orders->total())]) : translate(':count orders with tax', ['count' => number_format($orders->total())])) }}</div>
        </div>
        <div class="d-flex gap-2">
            <form method="GET" action="{{ route('vendor.analytics.tax') }}" class="bo-search">
                @foreach(request()->except(['search', 'page']) as $key => $value)
                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                @endforeach
                <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="{{ translate('Search orders') }}" aria-label="{{ translate('Search orders') }}">
            </form>
            <a href="{{ $vatExportUrl }}" class="btn bo-btn-outline"><i class="fi fi-rr-download"></i> {{ translate('Export') }}</a>
        </div>
    </div>
    @if(count($orderRows))
        <div class="bo-table-wrap">
            <table class="bo-table">
                <thead>
                <tr>
                    <th>@include('admin-views.analytics.partials._sort-link', ['link' => $sortLinks['id'], 'label' => translate('Order ID')])</th>
                    <th>@include('admin-views.analytics.partials._sort-link', ['link' => $sortLinks['date'], 'label' => translate('Date')])</th>
                    <th>@include('admin-views.analytics.partials._sort-link', ['link' => $sortLinks['module'], 'label' => translate('Module')])</th>
                    <th class="text-end">@include('admin-views.analytics.partials._sort-link', ['link' => $sortLinks['order_amount'], 'label' => translate('Order amount')])</th>
                    <th class="text-end">
                        @include('admin-views.analytics.partials._sort-link', ['link' => $sortLinks['taxable_amount'], 'label' => translate('Taxable amount')])
                        <button type="button" class="bo-tax-hint" data-toggle="tooltip" data-report-hint data-placement="bottom" data-container="body" data-template='<div class="tooltip bo-tax-tooltip" role="tooltip"><div class="arrow"></div><div class="tooltip-inner"></div></div>' title="{{ translate('Taxable amount is the order value tax was charged on: the taxed items, plus the delivery charge when it was taxed. Tax-exempt items are left out.') }}" aria-label="{{ translate('Taxable amount is the order value tax was charged on: the taxed items, plus the delivery charge when it was taxed. Tax-exempt items are left out.') }}"><i class="fi fi-rr-info" aria-hidden="true"></i></button>
                    </th>
                    <th class="text-end">@include('admin-views.analytics.partials._sort-link', ['link' => $sortLinks['tax'], 'label' => translate('Tax')])</th>
                    <th class="text-center">@include('admin-views.analytics.partials._sort-link', ['link' => $sortLinks['tax_type'], 'label' => translate('Tax type')])</th>
                </tr>
                </thead>
                <tbody>
                @foreach($orderRows as $row)
                    <tr>
                        <td>
                            @if($row['url'])
                                <a href="{{ $row['url'] }}">#{{ $row['id'] }}</a>
                            @else
                                #{{ $row['id'] }}
                            @endif
                        </td>
                        <td>{{ $row['date'] }}</td>
                        <td>{{ $row['module_label'] }}</td>
                        <td class="text-end font-weight-bold">{{ $row['order_amount'] }}</td>
                        <td class="text-end">{{ $row['taxable_amount'] }}</td>
                        <td class="text-end bo-text-good font-weight-bold">{{ $row['tax'] }}</td>
                        <td class="text-center">
                            @if($row['basis_label'])
                                <div class="font-weight-bold">{{ $row['basis_label'] }}</div>
                                <small class="bo-text-{{ $row['type_tone'] }}">{{ $row['type_label'] }}</small>
                            @else
                                <span class="font-weight-bold bo-text-{{ $row['type_tone'] }}">{{ $row['type_label'] }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="bo-table-footer">
            <span>{{ (isSingularCount($orders->total()) ? translate(':from–:to of :total record', ['from' => $orders->firstItem(), 'to' => $orders->lastItem(), 'total' => $orders->total()]) : translate(':from–:to of :total records', ['from' => $orders->firstItem(), 'to' => $orders->lastItem(), 'total' => $orders->total()])) }}</span>
            {{ $orders->links() }}
        </div>
    @else
        @include('admin-views.analytics.partials._empty-list', ['message' => translate('No orders with tax in this period')])
    @endif
</div>

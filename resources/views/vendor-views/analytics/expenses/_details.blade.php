<div class="bo-panel">
    <div class="bo-panel__head">
        <h3 class="bo-panel__title">{{ translate('Expense details') }}</h3>
        <div class="d-flex gap-2">
            <form method="GET" action="{{ $filterUrl }}" class="bo-search">
                @foreach(request()->except(['search', 'page']) as $key => $value)
                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                @endforeach
                <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="{{ translate('Search by order ID or coupon code') }}" aria-label="{{ translate('Search by order ID or coupon code') }}">
            </form>
            <a href="{{ $exportUrl }}" class="btn bo-btn-outline"><i class="fi fi-rr-download"></i> {{ translate('Export') }}</a>
        </div>
    </div>
    <div class="bo-underline-tabs">
        @foreach($typeTabs as $tab)
            <a href="{{ $tab['url'] }}" class="{{ $type === $tab['key'] ? 'active' : '' }}" @if($type === $tab['key']) aria-current="page" @endif>{{ $tab['label'] }}</a>
        @endforeach
    </div>
    @if(count($expenseRows))
        <div class="bo-table-wrap">
            <table class="bo-table">
                <thead>
                <tr>
                    <th>{{ translate('Order ID') }}</th>
                    <th>{{ translate('Date') }}</th>
                    <th>{{ translate('Module') }}</th>
                    <th class="text-end">{{ translate('Order amount') }}</th>
                    <th class="text-center">{{ translate('Expense type') }}</th>
                    <th class="text-center">{{ translate('Coupon') }}</th>
                    <th class="text-end">{{ translate('Expense %') }}</th>
                    <th class="text-end">{{ translate('Expense') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach($expenseRows as $row)
                    <tr>
                        <td class="font-weight-bold">@if($row['url'])<a href="{{ $row['url'] }}">#{{ $row['order_id'] }}</a>@else #{{ $row['order_id'] }} @endif</td>
                        <td>{{ $row['date'] }}</td>
                        <td><span class="bo-module-badge bo-module-badge--{{ $row['module'] }}">{{ $row['module_label'] }}</span></td>
                        <td class="text-end">{{ $row['order_amount'] }}</td>
                        <td class="text-center">
                            <span class="bo-vendor-expenses__types">
                                @foreach($row['types'] as $expenseType)
                                    <span class="bo-vendor-expenses__type bo-vendor-expenses__type--{{ $expenseType['key'] }}">{{ $expenseType['label'] }}</span>
                                @endforeach
                            </span>
                        </td>
                        <td class="text-center">{{ $row['coupon_code'] ?? '—' }}</td>
                        <td class="text-end">{{ $row['expense_share'] }}%</td>
                        <td class="text-end font-weight-bold">{{ $row['expense'] }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="bo-table-footer">
            <span>{{ (isSingularCount($expenses->total()) ? translate(':from–:to of :total entry', ['from' => $expenses->firstItem(), 'to' => $expenses->lastItem(), 'total' => $expenses->total()]) : translate(':from–:to of :total entries', ['from' => $expenses->firstItem(), 'to' => $expenses->lastItem(), 'total' => $expenses->total()])) }}</span>
            {{ $expenses->links() }}
        </div>
    @else
        @include('admin-views.analytics.partials._empty-list', ['message' => translate('No expenses in this period')])
    @endif
</div>

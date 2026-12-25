<div class="bo-panel">
    <div class="bo-panel__head">
        <h3 class="bo-panel__title">{{ translate('Earnings details') }}</h3>
        <div class="d-flex gap-2">
            <form method="GET" action="{{ $filterUrl }}" class="bo-search">
                @foreach(request()->except(['search', 'page']) as $key => $value)
                    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                @endforeach
                <input type="search" name="search" value="{{ $filters['search'] }}" placeholder="{{ $isLedgerTab ? translate('Search by journal, order or reference') : translate('Search by order ID') }}" aria-label="{{ $isLedgerTab ? translate('Search by journal, order or reference') : translate('Search by order ID') }}">
            </form>
            @if(count($categoryOptions))
                <form method="GET" action="{{ $filterUrl }}">
                    @foreach(request()->except(['category', 'page']) as $key => $value)
                        <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                    @endforeach
                    <select name="category" class="form-select bo-select" data-report-auto-submit aria-label="{{ translate('Transaction category') }}">
                        <option value="">{{ translate('All categories') }}</option>
                        @foreach($categoryOptions as $value => $label)
                            <option value="{{ $value }}" {{ $selectedCategory === $value ? 'selected' : '' }}>{{ $label }}</option>
                        @endforeach
                    </select>
                </form>
            @endif
            <a href="{{ $exportUrl }}" class="btn bo-btn-outline"><i class="fi fi-rr-download"></i> {{ translate('Export') }}</a>
        </div>
    </div>
    <div class="bo-underline-tabs">
        @foreach($statusTabs as $tab)
            <a href="{{ $tab['url'] }}" class="{{ $status === $tab['key'] ? 'active' : '' }}">{{ $tab['label'] }}</a>
        @endforeach
    </div>
    @if($isLedgerTab && count($ledgerRows))
        <div class="bo-table-wrap">
            <table class="bo-table">
                <thead>
                <tr>
                    <th>{{ translate('Date') }}</th>
                    <th>{{ translate('Type') }}</th>
                    <th>{{ translate('Reference') }}</th>
                    <th>{{ translate('Payment method') }}</th>
                    <th>{{ translate('Module') }}</th>
                    <th class="text-end">{{ translate('Effect on my balance') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach($ledgerRows as $row)
                    <tr>
                        <td>{{ $row['date'] }}<div class="bo-bar__meta">{{ $row['number'] }}</div></td>
                        <td>{{ $row['type'] }}<div class="bo-bar__meta">{{ $row['category'] }}</div></td>
                        <td>
                            @if($row['reference']['url'])
                                <a href="{{ $row['reference']['url'] }}">{{ $row['reference']['label'] }}</a>
                            @else
                                {{ $row['reference']['label'] }}
                            @endif
                        </td>
                        <td>{{ $row['payment_method'] }}</td>
                        <td>@if($row['module'])<span class="bo-module-badge bo-module-badge--{{ $row['module'] }}">{{ $row['module_label'] }}</span>@else — @endif</td>
                        <td class="text-end font-weight-bold bo-text-{{ $row['tone'] }}">
                            {{ $row['amount'] }}
                            @if(count($row['effects']) > 0)
                                <div class="text-start fw-normal">
                                    @include('admin-views.analytics.partials._ledger-effects', ['effects' => $row['effects']])
                                    @include('admin-views.analytics.partials._ledger-entries', ['entries' => $row['entries']])
                                </div>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="bo-table-footer">
            <span>{{ (isSingularCount($transactions->total()) ? translate(':from–:to of :total entry', ['from' => $transactions->firstItem(), 'to' => $transactions->lastItem(), 'total' => $transactions->total()]) : translate(':from–:to of :total entries', ['from' => $transactions->firstItem(), 'to' => $transactions->lastItem(), 'total' => $transactions->total()])) }}</span>
            {{ $transactions->links() }}
        </div>
    @elseif(! $isLedgerTab && count($transactionRows))
        <div class="bo-table-wrap">
            <table class="bo-table">
                <thead>
                <tr>
                    <th>{{ translate('Order ID') }}</th>
                    <th>{{ translate('Date') }}</th>
                    <th>{{ translate('Module') }}</th>
                    <th class="text-end">{{ translate('Order amount') }}</th>
                    <th class="text-end">{{ translate('Commission') }}</th>
                    <th class="text-end">{{ translate('Delivery charge') }}</th>
                    <th class="text-end">{{ translate('My earning') }}</th>
                    <th>{{ translate('Status') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach($transactionRows as $row)
                    <tr>
                        <td>@if($row['url'])<a href="{{ $row['url'] }}">#{{ $row['order_id'] }}</a>@else #{{ $row['order_id'] }} @endif</td>
                        <td>{{ $row['date'] }}</td>
                        <td><span class="bo-module-badge bo-module-badge--{{ $row['module'] }}">{{ $row['module_label'] }}</span></td>
                        <td class="text-end">{{ $row['order_amount'] }}</td>
                        <td class="text-end bo-text-bad">{{ $row['commission'] }}</td>
                        <td class="text-end">{{ $row['delivery_charge'] }}</td>
                        <td class="text-end font-weight-bold">{{ $row['earning'] }}</td>
                        <td><span class="bo-status__pill bo-status-pill--{{ $row['status'][0] }}">{{ $row['status'][1] }}</span></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="bo-table-footer">
            <span>{{ (isSingularCount($transactions->total()) ? translate(':from–:to of :total entry', ['from' => $transactions->firstItem(), 'to' => $transactions->lastItem(), 'total' => $transactions->total()]) : translate(':from–:to of :total entries', ['from' => $transactions->firstItem(), 'to' => $transactions->lastItem(), 'total' => $transactions->total()])) }}</span>
            {{ $transactions->links() }}
        </div>
    @else
        @include('admin-views.analytics.partials._empty-list', ['message' => translate('No earnings in this period')])
    @endif
</div>

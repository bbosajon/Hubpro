<div class="bo-panel bo-details bo-vendor-withdrawals__table mb-4">
    <div class="bo-panel__head">
        <div>
            <h3 class="bo-panel__title">{{ translate('Withdraw methods') }}</h3>
            <div class="bo-bar__meta">{{ translate('Requests and amount per method, with average decision time') }}</div>
        </div>
    </div>
    @if(count($methods))
        <div class="bo-table-wrap">
            <table class="bo-table">
                <thead>
                <tr>
                    <th>{{ translate('Method') }}</th>
                    <th class="text-end">{{ translate('Requests') }}</th>
                    <th class="text-end">{{ translate('Amount') }}</th>
                    <th>{{ translate('Avg. decision time') }}</th>
                    <th>{{ translate('Approval rate') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach($methods as $method)
                    <tr>
                        <td>{{ $method['name'] }}</td>
                        <td class="text-end">{{ $method['requests'] }}</td>
                        <td class="text-end font-weight-bold">{{ $method['amount'] }}</td>
                        <td>{{ $method['decision_time'] }}</td>
                        <td>
                            @if($method['approval_rate'] === null)
                                <span class="bo-bar__meta">{{ translate('Not decided yet') }}</span>
                            @else
                                <span class="bo-status__pill {{ $method['denied'] > 0 ? 'bo-status-pill--cancelled' : 'bo-status-pill--completed' }}">{{ $method['approval_rate'] }}%@if($method['denied'] > 0) · {{ translate(':count denied', ['count' => $method['denied']]) }}@endif</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="bo-table-footer">
            <span>{{ (isSingularCount(count($methods)) ? translate(':count method used', ['count' => count($methods)]) : translate(':count methods used', ['count' => count($methods)])) }} · {{ $periodLabel }}</span>
            <span class="bo-bar__meta">{{ translate('Decision time uses the last update of each request') }}</span>
        </div>
    @else
        <div class="bo-empty">{{ translate('No payout requests in this period') }}</div>
    @endif
</div>

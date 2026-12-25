<div class="table-responsive">
    <table class="table table-hover table-borderless align-middle mb-0 w-100">
        <thead class="thead-light text-capitalize text-nowrap">
        <tr>
            <th class="ps-4">{{ translate('Serial') }}</th>
            <th>{{ translate('Transaction ID') }}</th>
            <th>{{ translate('Delivery man name') }}</th>
            <th class="text-end">{{ translate('Amount') }}</th>
            <th class="pe-4">{{ translate('Transaction Date') }}</th>
        </tr>
        </thead>
        <tbody id="set-rows">
        @foreach ($transactions as $key => $transaction)
            <tr>
                <td class="ps-4">{{ $transactions->firstItem() + $key }}</td>
                <td>
                    <span class="badge badge-soft-info text-uppercase" title="{{ $transaction['transaction_id'] }}">
                        #{{ \Illuminate\Support\Str::limit((string) ($transaction['transaction_id'] ?: $transaction['id']), 8, '') }}
                    </span>
                </td>
                <td>
                    <div class="d-flex align-items-center gap-2">
                        <img class="avatar rounded-circle object-fit-cover flex-shrink-0" width="36" height="36" alt=""
                             src="{{ getStorageImages(path: $deliveryMan->image_full_url, type: 'backend-profile') }}">
                        <div class="d-flex flex-column">
                            <span class="fw-medium text-nowrap">{{ $deliveryMan['f_name'].' '.$deliveryMan['l_name'] }}</span>
                            @if (filled($deliveryMan['email']))
                                <a href="mailto:{{ $deliveryMan['email'] }}" class="fs-12 text-muted">{{ $deliveryMan['email'] }}</a>
                            @endif
                            @if (filled($deliveryMan['phone']))
                                <a href="tel:{{ $deliveryMan['country_code'].$deliveryMan['phone'] }}" class="fs-12 text-muted">{{ $deliveryMan['country_code'].$deliveryMan['phone'] }}</a>
                            @endif
                        </div>
                    </div>
                </td>
                <td class="text-end fw-semibold text-success text-nowrap">{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $transaction['credit']), currencyCode: getCurrencyCode(type: 'default')) }}</td>
                <td class="pe-4 text-nowrap">
                    <div class="d-flex flex-column">
                        <span>{{ date_format($transaction['created_at'], 'd M Y') }}</span>
                        <span class="fs-12 text-muted">{{ date_format($transaction['created_at'], 'h:i A') }}</span>
                    </div>
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
@if ($transactions->isEmpty())
    @include('layouts.admin.partials._empty-state', ['text' => 'no_data_found'], ['image' => 'default'])
@endif

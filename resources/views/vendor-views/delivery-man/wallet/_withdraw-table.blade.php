<div class="table-responsive">
    <table class="table table-hover table-borderless align-middle mb-0 w-100">
        <thead class="thead-light text-capitalize">
        <tr>
            <th class="pl-4">{{ translate('Serial') }}</th>
            <th>{{ translate('Info') }}</th>
            <th>{{ translate('Amount') }}</th>
            <th>{{ translate('Request Time') }}</th>
            <th class="text-center">{{ translate('Status') }}</th>
            <th class="text-center pr-4">{{ translate('Action') }}</th>
        </tr>
        </thead>
        <tbody>
        @foreach ($withdrawRequests as $key => $withdraw)
            <tr>
                <td class="pl-4">{{ $withdrawRequests->firstItem() + $key }}</td>
                <td>
                    <div class="d-flex align-items-center gap-2">
                        <img class="avatar rounded-circle object-fit-cover flex-shrink-0" width="36" height="36" alt=""
                             src="{{ getStorageImages(path: $deliveryMan->image_full_url, type: 'backend-profile') }}">
                        <div class="d-flex flex-column">
                            <span class="fw-medium">{{ $deliveryMan->f_name }} {{ $deliveryMan->l_name }}</span>
                            <span class="fs-12 text-muted">{{ $deliveryMan->email }}</span>
                            <span class="fs-12 text-muted">{{ $deliveryMan->country_code.$deliveryMan->phone }}</span>
                        </div>
                    </div>
                </td>
                <td class="fw-semibold">{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $withdraw['amount']), currencyCode: getCurrencyCode()) }}</td>
                <td>
                    <div class="d-flex flex-column">
                        <span>{{ $withdraw->created_at->format('d M Y') }}</span>
                        <span class="fs-12 text-muted">{{ $withdraw->created_at->format('h:i A') }}</span>
                    </div>
                </td>
                <td class="text-center">
                    @if ($withdraw->approved == \App\Services\New\WithdrawRequestService::APPROVAL_PENDING)
                        <span class="badge badge-soft-warning">{{ translate('Pending') }}</span>
                    @elseif ($withdraw->approved == \App\Services\New\WithdrawRequestService::APPROVAL_APPROVED)
                        <span class="badge badge-soft-success">{{ translate('Approved') }}</span>
                    @else
                        <span class="badge badge-soft-danger">{{ translate('Denied') }}</span>
                    @endif
                </td>
                <td class="text-center pr-4">
                    <button type="button"
                            data-toggle="tooltip"
                            class="btn btn-outline-info btn-sm square-btn withdraw-info-show"
                            data-action="{{ route('vendor.delivery-man.withdraw.details', [$withdraw['id']]) }}"
                            title="{{ translate('View') }}">
                        <i class="tio-invisible"></i>
                    </button>
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>

@if ($withdrawRequests->isEmpty())
    <div class="py-5 text-center">
        <img src="{{ dynamicAsset(path: 'public/assets/back-end/img/not_data.svg') }}" alt="">
        <p class="text-muted mt-3 mb-0">{{ translate('No withdraw request found') }}</p>
    </div>
@endif

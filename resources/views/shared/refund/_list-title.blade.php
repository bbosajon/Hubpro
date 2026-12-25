@switch($status)
    @case(\App\Services\New\RefundRequestService::STATUS_PENDING)
        {{ translate('Pending Refund Requests List') }}
        @break
    @case(\App\Services\New\RefundRequestService::STATUS_APPROVED)
        {{ translate('Approved Refund Requests List') }}
        @break
    @case(\App\Services\New\RefundRequestService::STATUS_REFUNDED)
        {{ translate('Refunded Refund Requests List') }}
        @break
    @case(\App\Services\New\RefundRequestService::STATUS_REJECTED)
        {{ translate('Rejected Refund Requests List') }}
        @break
    @default
        {{ translate('Refund request list') }}
@endswitch

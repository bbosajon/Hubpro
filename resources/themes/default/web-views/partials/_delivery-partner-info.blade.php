<div class="row g-2">
    @if(!empty($deliveryPartnerTracking['delivery_partner']))
        <div class="col-sm-6 col-xl-4">
            <div class="media gap-3">
                <img loading="lazy" decoding="async" alt="{{ translate('Delivery service name') }}" width="20"
                     src="{{ theme_asset(path: 'public/assets/front-end/img/icons/van.png') }}">
                <div class="media-body">
                    <div class="text-muted text-capitalize">
                        {{ translate('Delivery service name') }}
                    </div>
                    <div class="font-weight-bold">{{ $deliveryPartnerTracking['delivery_partner'] }}</div>
                </div>
            </div>
        </div>
    @endif
    @if(!empty($deliveryPartnerTracking['tracking_number']))
        <div class="col-sm-6 col-xl-4">
            <div class="media gap-3">
                <img loading="lazy" decoding="async" alt="{{ translate('Tracking ID') }}" width="20"
                     src="{{ theme_asset(path: 'public/assets/front-end/img/icons/track_order.png') }}">
                <div class="media-body">
                    <div class="text-muted">{{ translate('Tracking ID') }}</div>
                    <div class="font-weight-bold">{{ $deliveryPartnerTracking['tracking_number'] }}</div>
                </div>
            </div>
        </div>
    @endif
    @if(!empty($deliveryPartnerTracking['shipment_status']))
        <div class="col-sm-6 col-xl-4">
            <div class="media gap-3">
                <img loading="lazy" decoding="async" alt="{{ translate('Shipment Status') }}" width="20"
                     src="{{ theme_asset(path: 'public/assets/front-end/img/icons/track_order.png') }}">
                <div class="media-body">
                    <div class="text-muted">{{ translate('Shipment Status') }}</div>
                    <div class="font-weight-bold text-capitalize">{{ $deliveryPartnerTracking['shipment_status_label'] }}</div>
                </div>
            </div>
        </div>
    @endif
</div>
<div class="border-top mt-2 pt-2 fs-12 text-muted">
    {{ $deliveryPartnerTracking['instruction'] ?? '' }}
</div>
@if(($showTrackingLink ?? true) && !empty($deliveryPartnerTracking['tracking_url']))
    <div class="mt-2">
        <a class="btn btn-outline-primary btn-sm text-capitalize" href="{{ $deliveryPartnerTracking['tracking_url'] }}"
           target="_blank" rel="noopener">{{ translate('Track with delivery partner') }}</a>
    </div>
@endif

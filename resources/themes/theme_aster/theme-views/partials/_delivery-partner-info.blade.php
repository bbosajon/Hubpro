<address class="mb-0">
    @if(!empty($deliveryPartnerTracking['delivery_partner']))
        <dl class="mb-0 flexible-grid sm-down-1 width--15">
            <dt>{{translate('Current delivery partner')}}</dt>
            <dd class="text-capitalize">{{$deliveryPartnerTracking['delivery_partner']}}</dd>
        </dl>
    @endif
    @if(!empty($deliveryPartnerTracking['tracking_number']))
        <dl class="mb-0 flexible-grid sm-down-1 width--15">
            <dt>{{translate('Tracking Number')}}</dt>
            <dd>{{$deliveryPartnerTracking['tracking_number']}}</dd>
        </dl>
    @endif
    @if(!empty($deliveryPartnerTracking['shipment_status']))
        <dl class="mb-0 flexible-grid sm-down-1 width--15">
            <dt>{{translate('Shipment Status')}}</dt>
            <dd class="text-capitalize">{{$deliveryPartnerTracking['shipment_status_label']}}</dd>
        </dl>
    @endif
    @if(($showTrackingLink ?? true) && !empty($deliveryPartnerTracking['tracking_url']))
        <dl class="mb-0 flexible-grid sm-down-1 width--15">
            <dt>{{translate('Track Shipment')}}</dt>
            <dd>
                <a href="{{$deliveryPartnerTracking['tracking_url']}}" target="_blank" rel="noopener">
                    {{translate('Open Link')}}
                </a>
            </dd>
        </dl>
    @endif
</address>
<div class="fs-12 opacity-75 mt-2">
    {{ $deliveryPartnerTracking['instruction'] ?? '' }}
</div>

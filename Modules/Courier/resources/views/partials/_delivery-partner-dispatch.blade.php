@php($bs = (int) ($courierBs ?? 5))
@php($courierProviderOptions = array_map(
    static fn (array $provider): array => ['level_labels' => array_map('translate', $provider['level_labels'] ?? [])] + $provider,
    $courierProviders ?? [],
))

@if ($courierDispatchAvailable && !empty($courierProviders))
    @if ($bs === 5)
        <div class="offcanvas offcanvas-end" tabindex="-1" id="sendToCourierOffcanvas"
             aria-labelledby="sendToCourierOffcanvasLabel" style="--bs-offcanvas-width: 620px;">
            <form action="{{ route($courierRoutes['dispatch']) }}" method="POST" class="d-flex flex-column h-100">
                @csrf
                <input type="hidden" name="replace_existing" id="courier_replace_existing" value="0">
                <div class="offcanvas-header bg-section border-bottom">
                    <h5 class="offcanvas-title fw-bold" id="sendToCourierOffcanvasLabel">
                        <span id="courier-offcanvas-heading">{{ translate('Required Information') }}</span> - <span id="courier-offcanvas-provider-label" class="text-capitalize"></span>
                    </h5>
                    <button type="button" class="btn btn-circle border-0 fs-12 text-dark bg-section2 shadow-none"
                            data-bs-dismiss="offcanvas" aria-label="Close">
                        <i class="fi fi-rr-cross d-flex"></i>
                    </button>
                </div>
                <div class="offcanvas-body">
                    @include('courier::partials._delivery-partner-fields')
                </div>
                <div class="offcanvas-footer shadow-popup bg-white p-3 d-flex gap-3">
                    <button type="button" class="btn btn-secondary flex-fill courier-dispatch-reset">{{ translate('Reset') }}</button>
                    <button type="submit" class="btn btn-primary flex-fill courier-dispatch-save" disabled>{{ translate('Save') }}</button>
                </div>
            </form>
        </div>
    @else
        <div class="offcanvas-sidebar" id="sendToCourierOffcanvas" style="--bs-offcanvas-width: 620px;">
            <div class="offcanvas-overlay" data-dismiss="offcanvas"></div>
            <div class="offcanvas-content bg-white shadow d-flex flex-column">
                <form action="{{ route($courierRoutes['dispatch']) }}" method="POST" class="d-flex flex-column h-100">
                    @csrf
                    <input type="hidden" name="replace_existing" id="courier_replace_existing" value="0">
                    <div class="offcanvas-header bg-light border-bottom d-flex justify-content-between align-items-center p-3">
                        <h5 class="mb-0 font-weight-bold">
                            <span id="courier-offcanvas-heading">{{ translate('Required Information') }}</span> - <span id="courier-offcanvas-provider-label" class="text-capitalize"></span>
                        </h5>
                        <button type="button" class="close" data-dismiss="offcanvas" aria-label="Close">
                            <span aria-hidden="true">&times;</span>
                        </button>
                    </div>
                    <div class="offcanvas-body p-3 overflow-auto flex-grow-1">
                        @include('courier::partials._delivery-partner-fields')
                    </div>
                    <div class="offcanvas-footer offcanvas-footer-sticky p-3 border-top bg-white d-flex gap-3">
                        <button type="button" class="btn btn-secondary flex-fill courier-dispatch-reset">{{ translate('Reset') }}</button>
                        <button type="submit" class="btn btn-primary flex-fill courier-dispatch-save" disabled>{{ translate('Save') }}</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @include('courier::partials._delivery-partner-confirm-modals')

    <div id="courier-dispatch-config" class="d-none"
         data-providers="{{ json_encode($courierProviderOptions) }}"
         data-active-provider-id="{{ json_encode($courierActiveProvider) }}"
         data-active-provider-label="{{ json_encode($courierShipment['delivery_partner'] ?? null) }}"
         data-stored-details="{{ json_encode((object) $courierDispatchDetails) }}"
         data-dispatch-url="{{ json_encode(route($courierRoutes['dispatch'])) }}"
         data-revise-url="{{ json_encode(route($courierRoutes['revise'])) }}"
         data-host-order-reference="{{ json_encode((string) $courierOrder['id']) }}"
         data-placeholder="{{ json_encode(translate('Select')) }}"
         data-loading-text="{{ json_encode(translate('Loading')) }}"
         data-required-field-template="{{ json_encode(__('validation.required', ['attribute' => ':field'])) }}"
         data-required-fields-text="{{ json_encode(translate('Please fill all the required fields')) }}"
         data-select-partner-text="{{ json_encode(translate('Please select a delivery partner first')) }}"
         data-lookup-failed-text="{{ json_encode(translate('Could not load options from the delivery partner')) }}"
         data-lookup-unavailable-text="{{ json_encode(translate('The delivery partner did not return any options')) }}"
         data-dispatch-heading="{{ json_encode(translate('Required Information')) }}"
         data-revise-heading="{{ json_encode(translate('Update Delivery Information')) }}"
         data-idle-text="{{ json_encode(translate('Fill weight and location, then estimate')) }}"
         data-not-supported-text="{{ json_encode(translate('Charge estimate is not available for this provider')) }}"
         data-calc-text="{{ json_encode(translate('Calculating...')) }}"
         data-csrf-token="{{ csrf_token() }}"></div>

    <script src="{{ dynamicAsset(path: 'public/Modules/Courier/module-assets/js/delivery-partner-dispatch.js') }}"></script>
@endif

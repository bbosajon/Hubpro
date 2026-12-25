<div class="modal fade" id="pay-commission-due-modal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <form class="modal-content js-commission-due-payment-form" action="{{ route('vendor.business-settings.withdraw.pay-commission-due') }}" method="POST">
            @csrf
            <div class="modal-header border-0 pb-0">
                <h5 class="modal-title fw-bold">{{ translate('Pay Commission Due') }}</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="{{ translate('Close') }}">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <div class="bg-light rounded d-flex justify-content-between align-items-center gap-2 p-3 mb-3">
                    <span class="fs-14 text-muted">{{ translate('Total Commission Due') }}</span>
                    <span class="fs-18 fw-bold text-dark">{{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $walletSummary['payableCommissionDue']), currencyCode: getCurrencyCode(type: 'default')) }}</span>
                </div>

                @if ($walletSummary['canPayCommissionDueFromBalance'] || $commissionDuePaymentOptions['has_any'])
                    @if ($walletSummary['canPayCommissionDueFromBalance'])
                        <div class="border rounded p-3 mb-3">
                            <label class="d-flex align-items-start gap-2 mb-0 cursor-pointer js-commission-due-option" data-selected-class="border-primary" for="commission-due-pay-balance">
                                <input type="radio" class="position-static mt-1" name="payment_method" id="commission-due-pay-balance" value="{{ \App\Services\New\VendorCommissionDuePaymentService::METHOD_WALLET }}">
                                <span class="d-flex flex-column">
                                    <span class="fs-14 text-capitalize text-dark">{{ translate('Pay from withdrawable balance') }}</span>
                                    <span class="fs-12 text-muted">
                                        {{ translate('Available') }}: {{ setCurrencySymbol(amount: usdToDefaultCurrency(amount: $walletSummary['withdrawableBalance']), currencyCode: getCurrencyCode(type: 'default')) }}
                                    </span>
                                </span>
                            </label>
                        </div>
                    @endif

                    @if ($commissionDuePaymentOptions['gateways'] !== [])
                        <div class="border rounded p-3 mb-3">
                            <div class="d-flex align-items-end gap-2 mb-3">
                                <h6 class="mb-0 text-nowrap">{{ translate('Pay Via Online') }}</h6>
                                <span class="fs-10 text-capitalize text-muted">({{ translate('Faster & secure way to pay') }})</span>
                            </div>
                            <div class="row g-2">
                                @foreach ($commissionDuePaymentOptions['gateways'] as $gateway)
                                    <div class="col-sm-6">
                                        <label class="border rounded d-flex align-items-center gap-2 px-3 py-2 mb-0 w-100 js-commission-due-option {{ $gateway['is_supported'] ? 'cursor-pointer' : 'opacity-50' }}" data-selected-class="border-primary" for="commission-due-gateway-{{ $loop->index }}"
                                               @if (! $gateway['is_supported']) data-unsupported-message="{{ translate(':gateway only accepts payments in :currencies. Choose another payment method', ['gateway' => $gateway['title'], 'currencies' => implode(', ', array_slice($gateway['supported_currencies'], 0, 5))]) }}" @endif>
                                            <input type="radio" class="position-static m-0" name="payment_method" id="commission-due-gateway-{{ $loop->index }}" value="{{ $gateway['key'] }}" @disabled(! $gateway['is_supported'])>
                                            <img loading="lazy" decoding="async" width="30" src="{{ $gateway['image'] }}" alt="">
                                            <span class="d-flex flex-column">
                                                <span class="fs-14 text-capitalize text-dark">{{ $gateway['title'] }}</span>
                                                @if (! $gateway['is_supported'])
                                                    <span class="fs-10 text-danger">{{ translate('Only accepts payments in :currencies', ['currencies' => implode(', ', array_slice($gateway['supported_currencies'], 0, 5))]) }}</span>
                                                @endif
                                            </span>
                                        </label>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    @if ($commissionDuePaymentOptions['offline_methods'] !== [])
                        <div class="border rounded p-3">
                            <label class="d-flex align-items-center gap-2 mb-0 cursor-pointer" for="commission-due-pay-offline">
                                <input type="radio" class="position-static m-0" name="payment_method" id="commission-due-pay-offline" value="{{ \App\Services\New\VendorCommissionDuePaymentService::METHOD_OFFLINE }}">
                                <span class="fs-14 text-capitalize text-dark">{{ translate('Pay Offline') }}</span>
                            </label>

                            <div class="js-commission-due-offline-section d-none mt-3">
                                <div class="d-flex flex-wrap gap-2">
                                    @foreach ($commissionDuePaymentOptions['offline_methods'] as $offlineMethod)
                                        <label class="border rounded d-flex align-items-center gap-2 px-3 py-2 mb-0 cursor-pointer js-commission-due-option" data-selected-class="border-primary text-primary" for="commission-due-offline-method-{{ $offlineMethod['id'] }}">
                                            <input type="radio" class="position-static m-0 js-commission-due-offline-method" name="method_id" id="commission-due-offline-method-{{ $offlineMethod['id'] }}" value="{{ $offlineMethod['id'] }}" disabled>
                                            <span class="fs-13 text-capitalize">{{ $offlineMethod['name'] }}</span>
                                        </label>
                                    @endforeach
                                </div>

                                @foreach ($commissionDuePaymentOptions['offline_methods'] as $offlineMethod)
                                    <div class="js-commission-due-offline-fields d-none mt-3" data-method-id="{{ $offlineMethod['id'] }}">
                                        @if ($offlineMethod['details'] !== [])
                                            <div class="bg-light rounded p-3 mb-3">
                                                <h6 class="fs-14 text-capitalize mb-2">{{ $offlineMethod['name'] }} {{ translate('Information') }}</h6>
                                                <div class="row g-2 fs-12">
                                                    @foreach ($offlineMethod['details'] as $detail)
                                                        <div class="col-sm-6 d-flex gap-2">
                                                            <span class="text-muted">{{ $detail['label'] }}</span>
                                                            : <span class="text-dark">{{ $detail['value'] }}</span>
                                                        </div>
                                                    @endforeach
                                                </div>
                                            </div>
                                        @endif
                                        <div class="row">
                                            @foreach ($offlineMethod['inputs'] as $input)
                                                <div class="col-sm-6">
                                                    <div class="form-group">
                                                        <label class="title-color" for="commission-due-offline-{{ $offlineMethod['id'] }}-{{ $loop->index }}">
                                                            {{ $input['label'] }}
                                                            @if ($input['is_required'])
                                                                <span class="text-danger">*</span>
                                                            @endif
                                                        </label>
                                                        <input type="text" class="form-control" id="commission-due-offline-{{ $offlineMethod['id'] }}-{{ $loop->index }}"
                                                               name="method_informations[{{ $input['name'] }}]" placeholder="{{ $input['placeholder'] }}"
                                                               data-required="{{ $input['is_required'] ? 1 : 0 }}" disabled>
                                                    </div>
                                                </div>
                                            @endforeach
                                            <div class="col-12">
                                                <div class="form-group mb-0">
                                                    <label class="title-color" for="commission-due-offline-note-{{ $offlineMethod['id'] }}">{{ translate('Payment note') }}</label>
                                                    <textarea class="form-control" id="commission-due-offline-note-{{ $offlineMethod['id'] }}" name="payment_note" rows="3" maxlength="500" placeholder="{{ translate('Insert note') }}" disabled></textarea>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif
                @else
                    <div class="text-center py-4">
                        <h5 class="fs-14 text-muted mb-0">{{ translate('Payment methods are not available at this time.') }}</h5>
                    </div>
                @endif
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">{{ translate('Cancel') }}</button>
                <button type="submit" class="btn btn--primary js-commission-due-submit"
                        data-digital-label="{{ translate('Proceed to payment') }}"
                        data-offline-label="{{ translate('Submit for approval') }}"
                        data-balance-label="{{ translate('Pay now') }}"
                        data-loading-label="{{ translate('Opening payment page') }}…"
                        disabled>{{ translate('Proceed to payment') }}</button>
            </div>
        </form>
    </div>
</div>

@push('script')
    <script src="{{ dynamicAsset(path: 'public/assets/back-end/js/vendor/commission-due-payment.js') }}" defer></script>
@endpush

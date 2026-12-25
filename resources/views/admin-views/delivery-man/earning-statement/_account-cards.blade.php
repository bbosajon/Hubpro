@php
    $fullPhone = trim(($deliveryMan->country_code ?? '').' '.($deliveryMan->phone ?? ''));
@endphp
<div class="row g-3 mt-0">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header">
                <h4 class="mb-0 d-flex align-items-center gap-2">
                    <i class="fi fi-rr-user text-primary"></i>
                    {{ translate('Delivery Man Account') }}
                </h4>
            </div>
            <div class="card-body">
                <div class="d-flex align-items-center gap-3 p-3 mb-2 bg-section rounded-10">
                    <img class="avatar rounded-circle object-fit-cover flex-shrink-0" width="56" height="56" alt=""
                         src="{{ getStorageImages(path: $deliveryMan->image_full_url, type: 'backend-profile') }}">
                    <div class="d-flex flex-column gap-1 min-w-0">
                        <h4 class="mb-0 text-break">{{ $deliveryMan->f_name }} {{ $deliveryMan->l_name }}</h4>
                        <div>
                            @if ($deliveryMan->is_active == 1)
                                <span class="badge badge-soft-success">{{ translate('Active') }}</span>
                            @else
                                <span class="badge badge-soft-danger">{{ translate('In-Active') }}</span>
                            @endif
                        </div>
                    </div>
                </div>
                @include('admin-views.delivery-man.earning-statement._detail-row', ['label' => translate('Email'), 'value' => $deliveryMan->email, 'href' => $deliveryMan->email ? 'mailto:'.$deliveryMan->email : null])
                @include('admin-views.delivery-man.earning-statement._detail-row', ['label' => translate('Phone'), 'value' => $fullPhone, 'href' => $fullPhone !== '' ? 'tel:'.str_replace(' ', '', $fullPhone) : null, 'isLast' => true])
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header">
                <h4 class="mb-0 d-flex align-items-center gap-2">
                    <i class="fi fi-rr-bank text-primary"></i>
                    {{ translate('Bank information') }}
                </h4>
            </div>
            <div class="card-body">
                @include('admin-views.delivery-man.earning-statement._detail-row', ['label' => translate('Bank name'), 'value' => $deliveryMan->bank_name])
                @include('admin-views.delivery-man.earning-statement._detail-row', ['label' => translate('Branch'), 'value' => $deliveryMan->branch])
                @include('admin-views.delivery-man.earning-statement._detail-row', ['label' => translate('Holder name'), 'value' => $deliveryMan->holder_name])
                @include('admin-views.delivery-man.earning-statement._detail-row', ['label' => translate('Account no'), 'value' => $deliveryMan->account_no, 'isLast' => true])
            </div>
        </div>
    </div>
</div>

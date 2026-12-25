<div class="bo-card bo-vendor-withdrawals__payable mb-4">
    <div class="bo-vendor-withdrawals__payable-total">
        <div class="bo-vendor-withdrawals__payable-label">{{ $payable['total']['label'] }}</div>
        <div class="bo-vendor-withdrawals__payable-value" title="{{ $payable['total']['full_value'] }}">{{ $payable['total']['value'] }}</div>
    </div>
    @foreach($payable['parts'] as $part)
        <div class="bo-vendor-withdrawals__payable-part bo-vendor-withdrawals__payable-part--{{ $part['tone'] }}">
            <div class="d-flex justify-content-between align-items-center gap-2">
                <span class="bo-vendor-withdrawals__payable-part-label">{{ $part['label'] }}</span>
                <span class="bo-vendor-withdrawals__payable-part-value" title="{{ $part['full_value'] }}">{{ $part['value'] }}</span>
            </div>
            <div class="bo-bar__track bo-vendor-withdrawals__track" title="{{ $part['share'] }}%">
                <div class="bo-bar__fill" style="width: {{ $part['share'] }}%"></div>
            </div>
        </div>
    @endforeach
</div>

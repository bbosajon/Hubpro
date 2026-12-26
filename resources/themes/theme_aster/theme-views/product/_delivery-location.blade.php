@php
    $show = (config('delivery.enabled') || request()->boolean('delivery_preview'))
        && ($product->product_type ?? 'physical') === 'physical'
        && \Illuminate\Support\Facades\Schema::hasTable('delivery_areas');
    $areas = $show
        ? \Illuminate\Support\Facades\DB::table('delivery_areas')->where('status', 1)->orderBy('region')->orderBy('name')->get()
        : collect();
    $service = app(\App\Services\DeliveryQuoteService::class);
    $data = $areas->map(fn ($a) => ['region' => $a->region, 'name' => $a->name, 'quotes' => $service->quotes($a)])->values();
@endphp
@if ($data->isNotEmpty())
<div class="card" id="delivery-box">
    <div class="card-body">
        <h2 class="h5 mb-3">{{ translate('Choose your location') }}</h2>
        <select class="form-select mb-2" id="delivery-region" aria-label="{{ translate('Region') }}"></select>
        <select class="form-select mb-3" id="delivery-area" aria-label="{{ translate('Area') }}"></select>
        <div id="delivery-options" aria-live="polite"></div>
    </div>
</div>
<script>
(function () {
    const areas = @json($data);
    const region = document.getElementById('delivery-region');
    const area = document.getElementById('delivery-area');
    const list = document.getElementById('delivery-options');
    const line = (parent, text, cls) => {
        const el = document.createElement('div');
        el.textContent = text;
        el.className = cls || '';
        parent.appendChild(el);
        return el;
    };
    function showQuotes() {
        list.textContent = '';
        areas[area.value].quotes.forEach(q => {
            const item = document.createElement('label');
            item.className = 'd-block border-top py-2';
            list.appendChild(item);
            const radio = document.createElement('input');
            radio.type = 'radio';
            radio.name = 'delivery_option';
            radio.value = q.title;
            radio.className = 'form-check-input me-2';
            item.appendChild(radio);
            const title = document.createElement('strong');
            title.textContent = q.title;
            item.appendChild(title);
            line(item, 'Delivery fee UGX ' + Number(q.fee).toLocaleString('en-UG') + (q.rush ? ' (rush hour)' : ''));
            line(item, 'Expected ' + q.date, 'small text-muted');
            if (q.note) line(item, q.note, 'small text-muted');
        });
    }
    function showAreas() {
        area.length = 0;
        areas.forEach((a, i) => { if (a.region === region.value) area.add(new Option(a.name, i)); });
        showQuotes();
    }
    [...new Set(areas.map(a => a.region))].forEach(r => region.add(new Option(r, r)));
    region.addEventListener('change', showAreas);
    area.addEventListener('change', showQuotes);
    showAreas();
})();
</script>
@endif

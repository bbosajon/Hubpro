<?php

namespace Modules\Courier\app\Http\Requests\Admin;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Courier\app\Contracts\CourierCodAmountResolver;
use Modules\Courier\app\DataTransferObjects\Requests\OrderData;
use Modules\Courier\app\DataTransferObjects\Requests\RecipientData;
use Modules\Courier\app\Services\New\ProviderRegistry;
use Modules\Courier\CourierProviders\CourierProvider;

class SendToCourierRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'provider' => ['required', 'string', $this->providerMustBeEnabled()],
            'replace_existing' => ['nullable', 'boolean'],
            'host_order_reference' => ['required', 'string'],
            'store_id' => ['nullable', 'string'],
            'recipient_name' => [$this->presence('recipient_name'), 'string', 'max:100'],
            'recipient_phone' => [$this->presence('recipient_phone'), 'string', 'max:20'],
            'recipient_address' => [$this->presence('recipient_address'), 'string', 'max:220'],
            'city_id' => [$this->presence('city_id'), 'string'],
            'zone_id' => [$this->presence('zone_id'), 'string'],
            'area_id' => [$this->presence('area_id'), 'string'],
            'country_code' => [$this->presence('country_code'), 'string', 'max:2'],
            'postal_code' => [$this->presence('postal_code'), 'string', 'max:20'],
            'city_name' => [$this->presence('city_name'), 'string', 'max:100'],
            'state_province' => ['nullable', 'string', 'max:100'],
            'latitude' => [$this->presence('latitude'), 'numeric', 'between:-90,90'],
            'longitude' => [$this->presence('longitude'), 'numeric', 'between:-180,180'],
            'source_branch' => [$this->presence('source_branch'), 'string', 'max:100'],
            'source_branch_id' => ['nullable', 'string', 'max:100'],
            'destination_branch' => [$this->presence('destination_branch'), 'string', 'max:100'],
            'destination_branch_id' => ['nullable', 'string', 'max:100'],
            'weight' => [$this->presence('weight'), 'numeric', 'min:0', ...$this->weightCap()],
            'quantity' => ['nullable', 'integer', 'min:1'],
            'cod_amount' => ['required', 'numeric', 'min:0', ...$this->codAmountPrecision(), ...$this->codAmountCap(), $this->codCurrencyMustBeCollectable()],
            'order_value' => ['nullable', 'numeric', 'min:0'],
            'item_description' => ['nullable', 'string'],
            'delivery_type' => ['nullable', 'string', 'max:50'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    public function attributes(): array
    {
        return [
            'provider' => translate('Delivery Partner'),
            'host_order_reference' => translate('Order'),
            'store_id' => translate('Pickup Store'),
            'recipient_name' => translate('Receivers Name'),
            'recipient_phone' => translate('Receivers Phone'),
            'recipient_address' => translate('Delivery Address'),
            'city_id' => $this->locationLabel(level: 'city', fallback: 'Delivery_City'),
            'zone_id' => $this->locationLabel(level: 'zone', fallback: 'Delivery_Zone'),
            'area_id' => $this->locationLabel(level: 'area', fallback: 'Delivery_Area'),
            'country_code' => translate('Delivery Country'),
            'postal_code' => translate('Delivery Postal Code'),
            'city_name' => translate('Delivery City'),
            'state_province' => translate('State or Province'),
            'latitude' => translate('Delivery Point Latitude'),
            'longitude' => translate('Delivery Point Longitude'),
            'source_branch' => translate('Pickup Branch'),
            'destination_branch' => translate('Delivery Branch'),
            'weight' => translate('Parcel Weight'),
            'quantity' => translate('Number of Items'),
            'cod_amount' => translate('Cash to Collect'),
            'order_value' => translate('Order Value'),
            'item_description' => translate('Parcel Contents'),
            'delivery_type' => translate('Delivery Service'),
            'note' => translate('Rider Instructions'),
        ];
    }

    private function locationLabel(string $level, string $fallback): string
    {
        $labels = $this->driver()?->locationLabels() ?? [];

        return translate($labels[$level] ?? $fallback);
    }

    private function codAmountCap(): array
    {
        $driver = $this->driver();
        $codAmount = app(CourierCodAmountResolver::class)->resolveCodAmount(
            hostOrderReference: $this->filled('host_order_reference') ? (string) $this->input('host_order_reference') : null,
            currency: $driver?->currency(),
            decimals: $driver?->codAmountDecimals(),
        );

        return $codAmount === null ? [] : ['max:'.$codAmount];
    }

    private function codAmountPrecision(): array
    {
        return $this->driver()?->codAmountDecimals() === 0 ? ['integer'] : [];
    }

    private function weightCap(): array
    {
        $maximumWeight = $this->driver()?->maximumWeight();

        return $maximumWeight === null ? [] : ['max:'.$maximumWeight];
    }

    private function codCurrencyMustBeCollectable(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $currency = $this->driver()?->currency();

            if ((float) $value > 0 && ! app(CourierCodAmountResolver::class)->canCollectIn(currency: $currency)) {
                $fail(translate('This delivery partner collects cash in :currency, which is not an active currency in this store. Add :currency with its exchange rate under multi currency, or send the order with nothing to collect.', ['currency' => (string) $currency]));
            }
        };
    }

    private function presence(string $field): string
    {
        return in_array($field, $this->requiredFields(), true) ? 'required' : 'nullable';
    }

    private function requiredFields(): array
    {
        return $this->driver()?->requiredFields() ?? [];
    }

    private function driver(): ?CourierProvider
    {
        $registry = app(ProviderRegistry::class);
        $provider = (string) $this->input('provider');

        return $registry->has($provider) ? $registry->driver($provider) : null;
    }

    public function selectedProvider(): string
    {
        return (string) $this->input('provider');
    }

    public function replacesExistingShipment(): bool
    {
        return $this->boolean('replace_existing');
    }

    public function toOrderData(): OrderData
    {
        return new OrderData(
            hostOrderReference: (string) $this->input('host_order_reference'),
            providerStoreId: $this->filled('store_id') ? (string) $this->input('store_id') : null,
            recipient: new RecipientData(
                name: (string) $this->input('recipient_name'),
                phone: (string) $this->input('recipient_phone'),
                address: (string) $this->input('recipient_address'),
                cityId: $this->input('city_id'),
                zoneId: $this->input('zone_id'),
                areaId: $this->input('area_id'),
                countryCode: $this->input('country_code'),
                postalCode: $this->input('postal_code'),
                cityName: $this->input('city_name'),
                stateProvince: $this->input('state_province'),
                latitude: $this->input('latitude'),
                longitude: $this->input('longitude'),
                sourceBranchName: $this->input('source_branch'),
                sourceBranchId: $this->input('source_branch_id'),
                destinationBranchName: $this->input('destination_branch'),
                destinationBranchId: $this->input('destination_branch_id'),
            ),
            codAmount: (float) $this->input('cod_amount'),
            weight: (float) $this->input('weight'),
            note: $this->input('note'),
            itemDescription: $this->input('item_description'),
            quantity: (int) ($this->input('quantity') ?? 1),
            meta: array_filter([
                'delivery_type' => $this->filled('delivery_type') ? (string) $this->input('delivery_type') : null,
                'order_value' => $this->filled('order_value') ? (float) $this->input('order_value') : null,
            ], static fn ($value) => $value !== null),
        );
    }

    private function providerMustBeEnabled(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! app(ProviderRegistry::class)->isProviderEnabled((string) $value)) {
                $fail(translate('The selected delivery partner is not enabled'));
            }
        };
    }
}

<?php

namespace App\Builder;

use App\Models\ShippingAddress;
use App\Services\New\ShippingAddressService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Modules\Builder\app\Contracts\LocationProvider as LocationProviderContract;
use Modules\Builder\app\Services\StorefrontContext;
use Modules\Builder\app\ValueObjects\Storefront\AddressDTO;
use Modules\Builder\app\ValueObjects\StorefrontScope;

class LocationProvider implements LocationProviderContract
{
    private const SESSION_KEY = 'builder.selected_location';

    public function __construct(
        private StorefrontContext $context,
        private readonly ShippingAddressService $shippingAddressService,
    ) {}

    public function current(): ?array
    {
        $stored = Session::get(self::SESSION_KEY);
        if ($stored) {
            return $stored;
        }

        return $this->autoResolveFromSavedAddresses();
    }

    public function setCurrent(float $lat, float $lng, string $address, ?int $addressId = null): array
    {
        if ($addressId) {
            $row = $this->ownedAddress($addressId);
            $payload = $this->savedSelectionPayload($row);
        } else {
            $payload = [
                'id' => null,
                'lat' => $lat,
                'lng' => $lng,
                'address' => $address,
                'label' => null,
                'source' => 'map',
            ];
        }

        Session::put(self::SESSION_KEY, $payload);

        return $payload;
    }

    public function clear(): void
    {
        Session::forget(self::SESSION_KEY);
    }

    public function savedAddresses(): array
    {
        $customerId = $this->context->getUserId();
        if (! $customerId) {
            return [];
        }

        return $this->savedAddressRows(customerId: $customerId)
            ->map(fn (ShippingAddress $address) => $this->formatAddress($address))
            ->all();
    }

    public function addAddress(array $payload): array
    {
        $customerId = $this->requireAuthenticatedUser();

        $address = $this->shippingAddressService->createCustomerAddress(
            customerId: $customerId,
            columns: $this->addressColumns(payload: $payload),
        );

        return $this->formatAddress($address);
    }

    public function updateAddress(int $addressId, array $payload): array
    {
        $address = $this->ownedAddress($addressId);

        $updatedAddress = $this->shippingAddressService->update(
            id: $address->id,
            data: $this->addressColumns(payload: $payload, current: $address),
        );

        return $this->formatAddress($updatedAddress ?? $address);
    }

    public function deleteAddress(int $addressId): void
    {
        $this->shippingAddressService->delete(id: $this->ownedAddress($addressId)->id);

        $stored = Session::get(self::SESSION_KEY);
        if ($stored && (int) ($stored['id'] ?? 0) === $addressId) {
            $this->clear();
        }
    }

    public function storefrontZonePolygon(?StorefrontScope $scope = null): ?array
    {
        return null;
    }

    private function addressColumns(array $payload, ?ShippingAddress $current = null): array
    {
        return [
            'address_type' => $payload['address_type'] ?? $current?->address_type ?? 'Other',
            'contact_person_name' => $payload['contact_person_name'] ?? $current?->contact_person_name,
            'phone' => $payload['contact_person_number'] ?? $payload['phone'] ?? $current?->phone,
            'email' => $payload['contact_person_email'] ?? $payload['email'] ?? $current?->email,
            'address' => $payload['address'] ?? $current?->address ?? '',
            'city' => $payload['city'] ?? $current?->city,
            'zip' => $payload['zip'] ?? $current?->zip,
            'state' => $payload['state'] ?? $current?->state,
            'country' => $payload['country'] ?? $current?->country,
            'latitude' => $payload['latitude'] ?? $current?->latitude,
            'longitude' => $payload['longitude'] ?? $current?->longitude,
        ];
    }

    private function savedAddressRows(int $customerId): Collection
    {
        return $this->shippingAddressService->getList(
            dataLimit: 'all',
            filters: ['customer_id' => $customerId, 'is_guest' => 0],
        );
    }

    private function requireAuthenticatedUser(): int
    {
        $customerId = $this->context->getUserId();
        if (! $customerId) {
            throw ValidationException::withMessages(['auth' => translate('Unauthenticated') ?: 'Sign in required']);
        }

        return $customerId;
    }

    private function ownedAddress(int $addressId): ShippingAddress
    {
        $customerId = $this->requireAuthenticatedUser();

        $address = $this->shippingAddressService->find(id: $addressId, ownerId: (string) $customerId, isGuest: false);

        if (! $address) {
            throw ValidationException::withMessages(['address_id' => translate('Not found') ?: 'Address not found']);
        }

        return $address;
    }

    private function autoResolveFromSavedAddresses(): ?array
    {
        $customerId = $this->context->getUserId();
        if (! $customerId) {
            return null;
        }

        $address = $this->savedAddressRows(customerId: $customerId)->first();

        if (! $address) {
            return null;
        }

        $payload = $this->savedSelectionPayload($address);
        Session::put(self::SESSION_KEY, $payload);

        return $payload;
    }

    private function savedSelectionPayload(ShippingAddress $row): array
    {
        return [
            'id' => (int) $row->id,
            'lat' => (float) ($row->latitude ?? 0),
            'lng' => (float) ($row->longitude ?? 0),
            'address' => (string) $row->address,
            'label' => $row->address_type ?? 'Other',
            'address_type' => $row->address_type,
            'contact_person_name' => $row->contact_person_name,
            'contact_person_number' => $row->phone,
            'source' => 'saved',
        ];
    }

    private function formatAddress(ShippingAddress $address): array
    {
        return AddressDTO::fromArray([
            'id' => (int) $address->id,
            'address_type' => $address->address_type,
            'address' => (string) $address->address,
            'latitude' => (float) ($address->latitude ?? 0),
            'longitude' => (float) ($address->longitude ?? 0),
            'contact_person_name' => $address->contact_person_name,
            'contact_person_number' => $address->phone,
            'floor' => null,
            'road' => null,
            'house' => null,
            'zone_id' => 0,
        ])->toArray();
    }
}

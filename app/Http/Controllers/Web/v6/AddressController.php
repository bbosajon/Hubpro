<?php

namespace App\Http\Controllers\Web\v6;

use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\Address\AddRequest;
use App\Http\Requests\Customer\Address\DeleteRequest;
use App\Http\Requests\Customer\Address\UpdateRequest;
use App\Services\New\DeliveryCountryCodeService;
use App\Services\New\DeliveryRestriction\CountryCodeService;
use App\Services\New\DeliveryRestriction\ZipCodeService;
use App\Services\New\DeliveryZipCodeService;
use App\Services\New\ShippingAddressService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;

class AddressController extends Controller
{
    private const COUNTRY_RESTRICTION_SETTING = 'delivery_country_restriction';

    private const ZIP_CODE_RESTRICTION_SETTING = 'delivery_zip_code_area_restriction';

    private const DEFAULT_LOCATION_SETTING = 'default_location';

    private const DEFAULT_THEME = 'default';

    public function __construct(
        private readonly ShippingAddressService $shippingAddressService,
        private readonly DeliveryZipCodeService $deliveryZipCodeService,
        private readonly DeliveryCountryCodeService $deliveryCountryCodeService,
        private readonly CountryCodeService $countryCodeService,
        private readonly ZipCodeService $zipCodeService,
    ) {}

    public function create(): View
    {
        $zipRestrictStatus = getWebConfig(name: self::ZIP_CODE_RESTRICTION_SETTING);

        return view(themeViewName(key: 'account_address_add'), [
            'countries' => $this->deliveryCountries(),
            'zip_restrict_status' => $zipRestrictStatus,
            'zip_codes' => $this->deliveryZipCodes(isRestricted: $zipRestrictStatus),
            'default_location' => getWebConfig(name: self::DEFAULT_LOCATION_SETTING),
            ...$this->addressFormOptions(selectedAddressType: ShippingAddressService::TYPE_HOME, selectedAddressUsage: ShippingAddressService::USAGE_SHIPPING),
        ]);
    }

    public function index(): View|RedirectResponse
    {
        $customerId = $this->resolveCustomerId();

        if ($customerId === null) {
            return redirect()->route('home');
        }

        $zipRestrictStatus = getWebConfig(name: self::ZIP_CODE_RESTRICTION_SETTING);
        $countries = $this->deliveryCountries();
        $shippingAddresses = $this->shippingAddressService->getList(dataLimit: 'all', filters: ['customer_id' => $customerId, 'is_guest' => 0]);
        ShippingAddressService::attachAddressLabels(addresses: $shippingAddresses);

        return view(themeViewName(key: 'account_address'), [
            'shippingAddresses' => $shippingAddresses,
            'country_restrict_status' => getWebConfig(name: self::COUNTRY_RESTRICTION_SETTING),
            'zip_restrict_status' => $zipRestrictStatus,
            'countries' => $countries,
            'zip_codes' => $this->deliveryZipCodes(isRestricted: $zipRestrictStatus),
            'countriesName' => array_column($countries, 'name'),
            'countriesCode' => array_column($countries, 'code'),
            ...$this->addressFormOptions(selectedAddressType: ShippingAddressService::TYPE_HOME, selectedAddressUsage: ShippingAddressService::USAGE_SHIPPING),
        ]);
    }

    public function store(AddRequest $request): RedirectResponse
    {
        $deliveryRefusal = $this->deliveryRefusalMessage(country: $request['country'], zipCode: $request['zip']);

        if ($deliveryRefusal !== null) {
            ToastMagic::error($deliveryRefusal);

            return back();
        }

        $this->shippingAddressService->createAccountAddress(customerId: (int) auth('customer')->id(), data: $request->all());

        ToastMagic::success(translate(':item added successfully', ['item' => translate('Address')]));

        return theme_root_path() === self::DEFAULT_THEME ? back() : redirect()->route('user-profile');
    }

    public function edit(string $id): View|RedirectResponse
    {
        $customerId = $this->resolveCustomerId();

        $shippingAddress = $customerId === null
            ? null
            : $this->shippingAddressService->find(id: $id, ownerId: (string) $customerId, isGuest: false);

        if ($shippingAddress === null) {
            ToastMagic::warning(translate('Access denied'));

            return back();
        }

        $zipRestrictStatus = getWebConfig(name: self::ZIP_CODE_RESTRICTION_SETTING);
        $deliveryCountries = $this->deliveryCountries();

        return view(themeViewName(key: 'account_address_edit'), [
            'shippingAddress' => $shippingAddress,
            'country_restrict_status' => getWebConfig(name: self::COUNTRY_RESTRICTION_SETTING),
            'zip_restrict_status' => $zipRestrictStatus,
            'delivery_countries' => $deliveryCountries,
            'delivery_zipcodes' => $this->deliveryZipCodes(isRestricted: $zipRestrictStatus),
            'countriesName' => array_column($deliveryCountries, 'name'),
            'countriesCode' => array_column($deliveryCountries, 'code'),
            ...$this->addressFormOptions(
                selectedAddressType: ShippingAddressService::resolveAddressTypeOption(addressType: $shippingAddress->address_type),
                selectedAddressUsage: (int) $shippingAddress->is_billing,
            ),
        ]);
    }

    public function update(UpdateRequest $request): RedirectResponse
    {
        $customerId = $this->resolveCustomerId();

        if ($this->findCustomerAddress(id: $request['id'], customerId: $customerId) === null) {
            ToastMagic::error(translate('Address not found'));

            return $this->redirectAfterAddressUpdate();
        }

        $deliveryRefusal = $this->deliveryRefusalMessage(country: $request['country'], zipCode: $request['zip']);

        if ($deliveryRefusal !== null) {
            ToastMagic::error($deliveryRefusal);

            return back();
        }

        $this->shippingAddressService->updateAccountAddress(
            id: $request['id'],
            data: $request->all(),
            ownerId: (string) $customerId,
        );

        ToastMagic::success(translate(':item updated successfully', ['item' => translate('Address')]));

        return $this->redirectAfterAddressUpdate();
    }

    public function delete(DeleteRequest $request): RedirectResponse
    {
        $shippingAddress = $this->findCustomerAddress(id: $request['id'], customerId: $this->resolveCustomerId());

        if ($shippingAddress === null) {
            ToastMagic::error(translate('Address not found'));

            return redirect()->back();
        }

        $this->shippingAddressService->delete(id: $shippingAddress->id);

        ToastMagic::success(translate('Address deleted successfully'));

        return redirect()->back();
    }

    /** @return array{addressTypeOptions: array<string, string>, addressUsageOptions: array<int, string>, selectedAddressType: string, selectedAddressUsage: int} */
    private function addressFormOptions(string $selectedAddressType, int $selectedAddressUsage): array
    {
        return [
            'addressTypeOptions' => ShippingAddressService::getAddressTypeOptions(),
            'addressUsageOptions' => ShippingAddressService::getAddressUsageOptions(),
            'selectedAddressType' => $selectedAddressType,
            'selectedAddressUsage' => $selectedAddressUsage === ShippingAddressService::USAGE_BILLING ? ShippingAddressService::USAGE_BILLING : ShippingAddressService::USAGE_SHIPPING,
        ];
    }

    private function findCustomerAddress(mixed $id, ?int $customerId): ?Model
    {
        if ($customerId === null || ! is_scalar($id)) {
            return null;
        }

        return $this->shippingAddressService->find(id: $id, ownerId: (string) $customerId, isGuest: false);
    }

    private function redirectAfterAddressUpdate(): RedirectResponse
    {
        return theme_root_path() === self::DEFAULT_THEME
            ? redirect()->route('account-address')
            : redirect()->route('user-profile');
    }

    private function deliveryRefusalMessage(?string $country, mixed $zipCode): ?string
    {
        if (getWebConfig(name: self::COUNTRY_RESTRICTION_SETTING) && ! ($country !== null && $this->countryCodeService->isAllowed(countryName: $country))) {
            return translate('Delivery unavailable in this country!');
        }

        if (getWebConfig(name: self::ZIP_CODE_RESTRICTION_SETTING) && ! (is_scalar($zipCode) && $this->zipCodeService->isAllowed(zipCode: (string) $zipCode))) {
            return translate('Delivery unavailable in this zip code area');
        }

        return null;
    }

    /** @return array<int|string, array{code: string, name: string}> */
    private function deliveryCountries(): array
    {
        if (! getWebConfig(name: self::COUNTRY_RESTRICTION_SETTING)) {
            return COUNTRIES;
        }

        return $this->deliveryCountryCodeService->getDeliveryCountryArray(
            deliveryCountryCodes: $this->deliveryCountryCodeService->getList(dataLimit: 'all', sortBy: DeliveryCountryCodeService::SORT_OLDEST),
        );
    }

    private function deliveryZipCodes(mixed $isRestricted): Collection|int
    {
        return $isRestricted
            ? $this->deliveryZipCodeService->getList(dataLimit: 'all', sortBy: DeliveryZipCodeService::SORT_OLDEST)
            : 0;
    }

    private function resolveCustomerId(): ?int
    {
        return auth('customer')->check() ? (int) auth('customer')->id() : null;
    }
}

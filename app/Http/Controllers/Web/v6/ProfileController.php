<?php

namespace App\Http\Controllers\Web\v6;

use App\Contracts\CustomerAccountDeletionGuard;
use App\Enums\SessionKey;
use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\Profile\UpdateRequest;
use App\Services\New\CustomerService;
use App\Services\New\OrderService;
use App\Services\New\ShippingAddressService;
use App\Services\New\WishlistService;
use App\Traits\AccountDeletionBlockMessageTrait;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

class ProfileController extends Controller
{
    use AccountDeletionBlockMessageTrait;

    public function __construct(
        private readonly CustomerService $customerService,
        private readonly WishlistService $wishlistService,
        private readonly OrderService $orderService,
        private readonly ShippingAddressService $shippingAddressService,
        private readonly CustomerAccountDeletionGuard $accountDeletionGuard,
    ) {}

    public function show(): View
    {
        $viewName = themeViewName(key: 'user_profile');
        $customerId = (int) auth('customer')->id();
        $customer = $this->customerService->find(id: $customerId);
        $addresses = $this->shippingAddressService->getList(dataLimit: 'all', filters: ['customer_id' => $customerId, 'is_guest' => 0]);
        ShippingAddressService::attachAddressLabels(addresses: $addresses);

        return view($viewName, [
            'customer_detail' => $customer,
            'addresses' => $addresses,
            'wishlists' => $this->wishlistService->countForCustomer(customerId: $customerId),
            'total_order' => $this->orderService->count(filters: ['customer_id' => $customerId]),
            'total_loyalty_point' => $customer->loyalty_point,
            'totalWalletBalance' => $customer->wallet_balance,
            'isWalletEnabled' => getWebConfig(name: 'wallet_status') == 1,
            'isLoyaltyPointEnabled' => getWebConfig(name: 'loyalty_point_status') == 1,
        ]);
    }

    public function account(): View
    {
        return view(themeViewName(key: 'user_account'), [
            'customerDetail' => $this->customerService->find(id: auth('customer')->id()),
            'nameMaxLength' => UpdateRequest::NAME_MAX_LENGTH,
            'nameLimitMessage' => translate('You have reached the :max character limit', ['max' => UpdateRequest::NAME_MAX_LENGTH]),
        ]);
    }

    public function update(UpdateRequest $request): RedirectResponse
    {
        $this->customerService->updateProfile(
            id: auth('customer')->id(),
            data: $request->only(['f_name', 'l_name', 'phone', 'email', 'password']),
            image: $request->file('image'),
        );

        ToastMagic::info(translate('Updated successfully'));

        return redirect()->back();
    }

    public function delete(string $id): RedirectResponse
    {
        $customerId = auth('customer')->id();

        if ($customerId === null || $customerId != $id) {
            ToastMagic::warning(translate('Access denied').'!!');

            return back();
        }

        if ($this->orderService->count(filters: ['customer_id' => $customerId, 'order_status' => OrderService::ONGOING_STATUSES]) > 0) {
            ToastMagic::warning(translate('You cannot delete account due ongoing order'));

            return redirect()->back();
        }

        $blockingReason = $this->accountDeletionGuard->blockingReason(customerId: (int) $customerId);

        if ($blockingReason !== null) {
            ToastMagic::warning($this->accountDeletionBlockMessage(blockingReason: $blockingReason));

            return redirect()->back();
        }

        auth()->guard('customer')->logout();
        session()->forget(SessionKey::WISH_LIST);

        $this->customerService->delete(id: $customerId);

        ToastMagic::info(translate('Your account deleted successfully'));

        return redirect()->route('home');
    }
}

<?php

namespace App\View\Composers\Web;

use App\Services\Web\CustomerProfileMenuBuilder;
use Illuminate\View\View;

class ProfileSidebarComposer
{
    /** @var array<int, array<string, mixed>>|null */
    private ?array $resolved = null;

    public function __construct(
        private readonly CustomerProfileMenuBuilder $menuBuilder,
    ) {}

    public function compose(View $view): void
    {
        $customer = auth('customer')->user();

        $view->with([
            'profileMenu' => $this->resolved ??= $this->menuBuilder->build(),
            'accountLinks' => $this->getHeaderAccountLinks(),
            'profileCustomer' => $customer,
            'profileCard' => [
                'id' => $customer?->id ?? 0,
                'first_name' => $customer?->f_name ?? translate('Guest'),
                'last_name' => $customer?->l_name ?? translate('User'),
                'joined_at' => $customer?->created_at ? date('d M, Y', strtotime($customer->created_at)) : translate('N/A'),
                'image_full_url' => $customer?->image_full_url,
            ],
        ]);
    }

    private function getHeaderAccountLinks(): array
    {
        $chatType = getWebConfig(name: 'business_mode') === 'multi' ? 'vendor' : 'delivery-man';
        $accountLinks = [
            ['label' => translate('My Profile'), 'url' => route('user-account'), 'icon' => 'fi fi-rr-circle-user'],
            ['label' => translate('Orders'), 'url' => route('account-oder'), 'icon' => 'fi fi-rr-box-open'],
            ['label' => translate('Saved'), 'url' => route('wishlists.index'), 'icon' => 'fi fi-rr-heart'],
            ['label' => translate('Inbox'), 'url' => route('chat', ['type' => $chatType]), 'icon' => 'fi fi-rr-envelope'],
        ];

        if (getWebConfig(name: 'wallet_status')) {
            $accountLinks[] = ['label' => translate('Wallet'), 'url' => route('wallet'), 'icon' => 'fi fi-rr-wallet'];
        }

        return $accountLinks;
    }
}

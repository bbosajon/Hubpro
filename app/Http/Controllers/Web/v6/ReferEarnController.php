<?php

namespace App\Http\Controllers\Web\v6;

use App\Http\Controllers\Controller;
use App\Services\New\BusinessSettingService;
use App\Services\New\CustomerService;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

class ReferEarnController extends Controller
{
    public function __construct(
        private readonly CustomerService $customerService,
    ) {}

    public function index(): View|RedirectResponse
    {
        if (! (getWebConfig(name: BusinessSettingService::REFERRAL_EARNING_STATUS) ?? 0)) {
            ToastMagic::error(translate('You have no permission'));

            return redirect('/');
        }

        $customerId = (int) auth('customer')->id();
        $customer = $this->customerService->find(id: $customerId);

        if ($customer !== null && blank($customer->referral_code)) {
            $customer->setAttribute('referral_code', $this->customerService->ensureReferralCode(id: $customerId));
        }

        $companyName = (string) getWebConfig(name: 'company_name');

        return view(themeViewName(key: 'refer_earn'), [
            'customer_detail' => $customer,
            'referralShareText' => translate('Greetings, :company is the best eCommerce platform in the country. New here? Use :code as the referral code when you sign up on :company.', [
                'company' => $companyName,
                'code' => (string) $customer?->referral_code,
            ]),
            'referralShareLink' => url('/'),
        ]);
    }
}

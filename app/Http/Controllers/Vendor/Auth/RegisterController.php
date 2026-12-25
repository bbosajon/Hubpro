<?php

namespace App\Http\Controllers\Vendor\Auth;

use App\Enums\SessionKey;
use App\Events\VendorRegistrationEvent;
use App\Http\Controllers\BaseController;
use App\Http\Requests\Vendor\Auth\RegistrationRequest;
use App\Services\New\Auth\AdminAuthService;
use App\Services\New\Auth\VendorAuthService;
use App\Services\New\BusinessSettingService;
use App\Services\New\HelpTopicService;
use App\Services\New\ShopService;
use App\Services\New\VendorRegistrationReasonService;
use App\Services\New\VendorWalletService;
use App\Traits\CaptchaSessionTrait;
use App\Traits\EmailTemplateTrait;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class RegisterController extends BaseController
{
    use CaptchaSessionTrait;
    use EmailTemplateTrait;

    public function __construct(
        private readonly VendorAuthService $vendorAuthService,
        private readonly ShopService $shopService,
        private readonly VendorWalletService $sellerWalletService,
        private readonly AdminAuthService $adminAuthService,
        private readonly BusinessSettingService $businessSettingService,
        private readonly HelpTopicService $helpTopicService,
        private readonly VendorRegistrationReasonService $vendorRegistrationReasonService,
    ) {}

    public function index(?Request $request, ?string $type = null): View|Collection|LengthAwarePaginator|null|callable|RedirectResponse
    {
        if (! $this->businessSettingService->isVendorRegistrationOpen()) {
            ToastMagic::warning(translate('Access denied').'!!');

            return redirect('/');
        }
        $vendorRegistrationHeader = json_decode($this->businessSettingService->findBy(params: ['type' => 'vendor_registration_header'])?->value);
        $vendorRegistrationReasons = $this->vendorRegistrationReasonService->getList(
            dataLimit: 'all',
            filters: ['status' => 1],
            sortBy: VendorRegistrationReasonService::SORT_PRIORITY_DESC,
        );
        $sellWithUs = json_decode($this->businessSettingService->findBy(params: ['type' => 'vendor_registration_sell_with_us'])?->value);
        $downloadVendorApp = json_decode($this->businessSettingService->findBy(params: ['type' => 'download_vendor_app'])?->value);
        $businessProcess = json_decode($this->businessSettingService->findBy(params: ['type' => 'business_process_main_section'])?->value);
        $businessProcessStep = json_decode($this->businessSettingService->findBy(params: ['type' => 'business_process_step'])?->value);
        $helpTopics = $this->helpTopicService->getList(
            dataLimit: 'all',
            filters: ['type' => 'vendor_registration', 'status' => '1'],
        );

        return view(VIEW_FILE_NAMES['seller_registration'], compact('vendorRegistrationHeader', 'vendorRegistrationReasons', 'sellWithUs', 'downloadVendorApp', 'helpTopics', 'businessProcess', 'businessProcessStep'));
    }

    public function add(RegistrationRequest $request): JsonResponse|RedirectResponse
    {
        $result = $this->verifyCaptchaChallenge(request: $request, sessionKey: SessionKey::VENDOR_RECAPTCHA_KEY, action: 'register');
        if ($result && ! $result['status']) {
            return $this->registrationFailure(request: $request, message: $result['message'], isDefaultCaptchaRequired: $result['fallback']);
        }
        if ($this->adminAuthService->identityExists(identity: $request['email'])) {
            return $this->registrationFailure(request: $request, message: translate('Email has already been taken'));
        }

        $vendor = DB::transaction(function () use ($request) {
            $vendor = $this->vendorAuthService->create(
                data: $request->validated(),
                image: $request->file('image'),
            );

            $this->shopService->create(
                data: [
                    'seller_id' => $vendor->id,
                    'name' => $request['shop_name'],
                    'contact' => $request['phone'],
                    'address' => $request['shop_address'],
                    'tax_identification_number' => $request['tax_identification_number'],
                    'tin_expire_date' => $request['tin_expire_date'],
                ],
                images: [
                    'image' => $request->file('logo'),
                    'banner' => $request->file('banner'),
                    'bottom_banner' => $request->file('bottom_banner'),
                    'tin_certificate' => $request->file('tin_certificate'),
                ],
            );

            $this->sellerWalletService->createForSeller(sellerId: $vendor->id);

            return $vendor;
        });

        event(new VendorRegistrationEvent(email: $vendor->email, data: [
            'vendorName' => $vendor->f_name,
            'status' => $vendor->status,
            'subject' => translate('Vendor registration completed successfully'),
            'title' => translate('Vendor registration completed successfully'),
            'userType' => 'vendor',
            'templateName' => 'registration',
        ]));

        if (! $this->answersWithJson(request: $request)) {
            ToastMagic::success(translate('Vendor registration completed successfully'));

            return redirect()->route('vendor.auth.login');
        }

        return response()->json(
            ['status' => 1, 'redirectRoute' => route('vendor.auth.login')]
        );
    }

    private function registrationFailure(Request $request, string $message, bool $isDefaultCaptchaRequired = false): JsonResponse|RedirectResponse
    {
        if ($this->answersWithJson(request: $request)) {
            return response()->json([
                'error' => $message,
                'default_captcha_required' => $isDefaultCaptchaRequired,
            ]);
        }

        ToastMagic::error($message);

        return back()->withInput($request->except(['password', 'confirm_password']));
    }

    private function answersWithJson(Request $request): bool
    {
        return $request->ajax() || $request->expectsJson();
    }
}

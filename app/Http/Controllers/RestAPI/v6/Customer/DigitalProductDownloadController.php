<?php

namespace App\Http\Controllers\RestAPI\v6\Customer;

use App\Events\DigitalProductOtpVerificationEvent;
use App\Events\OtpSmsEvent;
use App\Http\Controllers\RestAPI\v6\BaseApiController;
use App\Http\Requests\Customer\Order\DigitalDownloadOtpResendRequest;
use App\Http\Requests\Customer\Order\DigitalDownloadOtpVerifyRequest;
use App\Services\New\DigitalProductOtpVerificationService;
use App\Services\New\GuestUserService;
use App\Services\New\OrderDetailService;
use App\Services\New\SettingService;
use App\Traits\CustomerOwnerTrait;
use App\Traits\OtpDeliveryTrait;
use App\Utils\DigitalFileStorage;
use Carbon\CarbonInterval;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\ApiPlayground\app\Attributes\ApiDoc;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DigitalProductDownloadController extends BaseApiController
{
    use CustomerOwnerTrait;
    use OtpDeliveryTrait;

    private const OTP_CONTACT_MISSING_STATUS = 2;

    private const DOWNLOAD_ACTION = 'download';

    private const OTP_MAIL_TEMPLATE = 'digital-product-otp';

    private const OTP_RESEND_TIME_SETTING = 'otp_resend_time';

    public function __construct(
        private readonly OrderDetailService $orderDetailService,
        private readonly DigitalProductOtpVerificationService $digitalProductOtpVerificationService,
        private readonly SettingService $settingService,
        private readonly GuestUserService $guestUserService,
    ) {}

    #[ApiDoc(
        summary: 'Download a purchased digital file, or send a download OTP for a guest order',
        description: 'Send a bearer token, or a guest_id for an unauthenticated shopper. A signed-in owner receives the file; a guest order receives an OTP instead.',
        tag: 'Order',
        query: ['guest_id' => 'nullable|integer'],
        status: [401, 403, 404, 429],
        auth: false,
        guard: 'api',
    )]
    public function download(Request $request, int|string $orderDetailId): JsonResponse|StreamedResponse
    {
        $owner = $this->resolveCustomerOwner($request);

        if ($owner === null) {
            return $this->customerOwnerNotResolved();
        }

        $orderDetail = $this->findOwnedOrderDetail(owner: $owner, orderDetailId: $orderDetailId);

        if ($orderDetail === null) {
            return $this->orderDetailNotFound();
        }

        if ($orderDetail->order->payment_status !== OrderDetailService::PAYMENT_STATUS_PAID) {
            return $this->responseFormatter(config: config('response.digital_download_payment_unconfirmed'));
        }

        if ($orderDetail->order->is_guest) {
            $contact = $this->getAddressContact(order: $orderDetail->order, missingAddressValue: '');

            return $this->sendDownloadOtp(orderDetail: $orderDetail, contact: $contact);
        }

        return $this->downloadFile(orderDetail: $orderDetail);
    }

    #[ApiDoc(
        summary: 'Send a new digital download OTP to the order contact',
        description: 'Send a bearer token, or a guest_id for an unauthenticated shopper.',
        tag: 'Order',
        status: [401, 403, 404, 422, 429],
        auth: false,
        guard: 'api',
    )]
    public function sendOtp(DigitalDownloadOtpResendRequest $request, int|string $orderDetailId): JsonResponse
    {
        $owner = $this->resolveCustomerOwner($request);

        if ($owner === null) {
            return $this->customerOwnerNotResolved();
        }

        $orderDetail = $this->findOwnedOrderDetail(owner: $owner, orderDetailId: $orderDetailId);

        if ($orderDetail === null) {
            return $this->orderDetailNotFound();
        }

        if ($orderDetail->order->payment_status !== OrderDetailService::PAYMENT_STATUS_PAID) {
            return $this->responseFormatter(config: config('response.digital_download_payment_unconfirmed'));
        }

        $waitSeconds = $this->digitalProductOtpVerificationService->getResendWaitSeconds(
            latestToken: $this->digitalProductOtpVerificationService->findBy(params: ['order_details_id' => $orderDetail->id]),
        );

        if ($waitSeconds > 0) {
            return $this->responseFormatter(config: config('response.otp_resend_wait'), content: [
                'status' => 0,
                'time_count_in_second' => $waitSeconds,
                'message' => translate('Please try again after :time', ['time' => CarbonInterval::seconds($waitSeconds)->cascade()->forHumans()]),
            ]);
        }

        $contact = $this->getAddressContact(order: $orderDetail->order, missingAddressValue: null);
        $token = $this->digitalProductOtpVerificationService->generateCode();

        $mailStatus = $this->getMailConfig()['status'] == 1
            ? $this->sendOtpMail(email: $contact['email'], userName: $contact['name'], token: $token)
            : 0;

        $smsStatus = $this->sendOtpSms(phone: $contact['phone'], token: $token);
        $isSent = $mailStatus || $smsStatus;

        if ($isSent) {
            $this->digitalProductOtpVerificationService->storeTokenForIdentities(
                orderDetailId: $orderDetail->id,
                identities: [$contact['email'], $contact['phone']],
                token: $token,
            );
        }

        return $this->responseFormatter(
            config: config($isSent ? 'response.digital_download_otp_sent' : 'response.digital_download_otp_send_failed'),
            content: [
                'mail_status' => $mailStatus,
                'sms_status' => $smsStatus,
                'status' => $isSent ? 1 : 0,
                'new_time' => getWebConfig(name: self::OTP_RESEND_TIME_SETTING) ?? 1,
            ],
        );
    }

    #[ApiDoc(
        summary: 'Verify a digital download OTP and download the file',
        description: 'Send a bearer token, or a guest_id for an unauthenticated shopper. Pass action=download to consume the OTP.',
        tag: 'Order',
        status: [401, 403, 404, 422, 429],
        auth: false,
        guard: 'api',
    )]
    public function verifyOtp(DigitalDownloadOtpVerifyRequest $request, int|string $orderDetailId): JsonResponse|StreamedResponse
    {
        $owner = $this->resolveCustomerOwner($request);

        if ($owner === null) {
            return $this->customerOwnerNotResolved();
        }

        $orderDetail = $this->findOwnedOrderDetail(owner: $owner, orderDetailId: $orderDetailId);

        if ($orderDetail === null) {
            return $this->orderDetailNotFound();
        }

        if ($orderDetail->order->payment_status !== OrderDetailService::PAYMENT_STATUS_PAID) {
            return $this->responseFormatter(config: config('response.digital_download_payment_unconfirmed'));
        }

        $failure = $this->digitalProductOtpVerificationService->verifyCode(orderDetailId: $orderDetail->id, token: (string) $request['otp']);

        if ($failure === DigitalProductOtpVerificationService::REASON_LOCKED) {
            return $this->responseFormatter(config: config('response.otp_attempts_blocked'));
        }

        if ($failure !== null) {
            return $this->responseFormatter(config: config('response.digital_download_otp_incorrect'));
        }

        if ($request['action'] === self::DOWNLOAD_ACTION) {
            $this->digitalProductOtpVerificationService->deleteBy(params: ['order_details_id' => $orderDetail->id]);
        }

        return $this->downloadFile(orderDetail: $orderDetail);
    }

    protected function guestUserService(): GuestUserService
    {
        return $this->guestUserService;
    }

    private function findOwnedOrderDetail(array $owner, int|string $orderDetailId): ?Model
    {
        return $this->orderDetailService->findForCustomerOwner(
            id: $orderDetailId,
            customerId: $owner['id'],
            isGuest: $owner['is_guest'],
            relations: ['order', 'product'],
        );
    }

    private function sendDownloadOtp(Model $orderDetail, array $contact): JsonResponse
    {
        $mailConfigStatus = $this->getMailConfig()['status'];
        $smsConfigStatus = $this->settingService->hasCachedActiveSmsGateway() ? 1 : 0;
        $configStatus = ['email_config_status' => $mailConfigStatus, 'sms_config_status' => $smsConfigStatus];

        if (! $mailConfigStatus && ! $smsConfigStatus) {
            return $this->responseFormatter(config: config('response.digital_download_otp_unavailable'), content: ['status' => 0, ...$configStatus]);
        }

        $token = $this->digitalProductOtpVerificationService->generateCode();

        if ($contact['email'] == '' && $contact['phone'] == '') {
            return $this->responseFormatter(config: config('response.digital_download_otp_contact_missing'), content: [
                'status' => self::OTP_CONTACT_MISSING_STATUS,
                'file_path' => '',
            ]);
        }

        $waitSeconds = $this->digitalProductOtpVerificationService->getResendWaitSeconds(
            latestToken: $this->findLatestToken(orderDetail: $orderDetail, contact: $contact),
        );

        if ($waitSeconds > 0) {
            return $this->responseFormatter(config: config('response.otp_resend_wait'), content: [
                'status' => 0,
                ...$configStatus,
                'time_count_in_second' => $waitSeconds,
            ]);
        }

        $mailStatus = $mailConfigStatus == 1
            ? $this->sendOtpMail(email: $contact['email'], userName: $contact['name'], token: $token)
            : 0;

        $smsStatus = $this->sendOtpSms(phone: $contact['phone'], token: $token);
        $isSent = $mailStatus || $smsStatus;
        $countdownSeconds = 0;

        if ($isSent) {
            $this->digitalProductOtpVerificationService->storeTokenForIdentities(
                orderDetailId: $orderDetail->id,
                identities: [$contact['email'], $contact['phone']],
                token: $token,
            );

            $countdownSeconds = $this->digitalProductOtpVerificationService->getResendCountdownSeconds(
                storedToken: $this->findLatestToken(orderDetail: $orderDetail, contact: $contact),
            );
        }

        return $this->responseFormatter(
            config: config($isSent ? 'response.digital_download_otp_sent' : 'response.digital_download_otp_send_failed'),
            content: [
                'status' => $isSent ? 1 : 0,
                ...$configStatus,
                'email_sent_status' => $mailStatus,
                'sms_sent_status' => $smsStatus,
                'time_count_in_second' => $countdownSeconds,
            ],
        );
    }

    private function sendOtpSms(?string $phone, int $token): int
    {
        if ($phone === null || $phone === '' || ! $this->settingService->hasCachedActiveSmsGateway()) {
            return 0;
        }

        return $this->isOtpDelivered(event: new OtpSmsEvent(phone: $phone, otp: (string) $token)) ? 1 : 0;
    }

    private function findLatestToken(Model $orderDetail, array $contact): ?Model
    {
        return $this->digitalProductOtpVerificationService->findLatestByIdentity(
            orderDetailId: $orderDetail->id,
            email: $contact['email'],
            phone: $contact['phone'],
        );
    }

    private function downloadFile(Model $orderDetail): JsonResponse|StreamedResponse
    {
        $digitalFile = DigitalFileStorage::orderDetailFile(orderDetail: $orderDetail);

        if ($digitalFile === null) {
            return $this->responseFormatter(config: config('response.digital_download_file_not_found'));
        }

        return DigitalFileStorage::download(located: $digitalFile);
    }

    private function getAddressContact(Model $order, ?string $missingAddressValue): array
    {
        $address = $order->shipping_address_data ?: $order->billing_address_data;

        if (! $address) {
            return ['name' => null, 'email' => $missingAddressValue, 'phone' => $missingAddressValue];
        }

        return [
            'name' => $address->contact_person_name ?? null,
            'email' => $address->email ?? null,
            'phone' => $address->phone ?? null,
        ];
    }

    private function sendOtpMail(?string $email, ?string $userName, int $token): int
    {
        if (empty($email)) {
            return 0;
        }

        return $this->isOtpDelivered(event: new DigitalProductOtpVerificationEvent(email: $email, data: [
            'userName' => $userName,
            'userType' => 'customer',
            'templateName' => self::OTP_MAIL_TEMPLATE,
            'subject' => translate('Verification Code'),
            'title' => translate('Verification Code').'!',
            'verificationCode' => $token,
        ])) ? 1 : 0;
    }

    private function getMailConfig(): array
    {
        $mailConfig = getWebConfig(name: 'mail_config');

        return $mailConfig['status'] == 0 ? getWebConfig(name: 'mail_config_sendgrid') : $mailConfig;
    }

    private function orderDetailNotFound(): JsonResponse
    {
        return $this->responseFormatter(config: config('response.order_not_found'));
    }
}

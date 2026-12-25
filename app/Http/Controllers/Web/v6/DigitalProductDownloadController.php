<?php

namespace App\Http\Controllers\Web\v6;

use App\Events\DigitalProductOtpVerificationEvent;
use App\Events\OtpSmsEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\Order\DigitalDownloadOtpResendRequest;
use App\Http\Requests\Customer\Order\DigitalDownloadOtpVerifyRequest;
use App\Services\New\DigitalProductOtpVerificationService;
use App\Services\New\DigitalProductVariationService;
use App\Services\New\OrderDetailService;
use App\Services\New\OrderService;
use App\Services\New\ProductRetailService;
use App\Services\New\SettingService;
use App\Traits\OtpDeliveryTrait;
use App\Utils\DigitalFileStorage;
use Carbon\Carbon;
use Carbon\CarbonInterval;
use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DigitalProductDownloadController extends Controller
{
    use OtpDeliveryTrait;

    private const OTP_REQUIRED_STATUS = 2;

    private const PRODUCT_TYPE_DIGITAL = 'digital';

    private const DIGITAL_TYPE_READY_PRODUCT = 'ready_product';

    private const DIGITAL_TYPE_READY_AFTER_SELL = 'ready_after_sell';

    private const OTP_MAIL_TEMPLATE = 'digital-product-otp';

    public function __construct(
        private readonly OrderService $orderService,
        private readonly OrderDetailService $orderDetailService,
        private readonly SettingService $settingService,
        private readonly DigitalProductOtpVerificationService $digitalProductOtpVerificationService,
        private readonly ProductRetailService $productRetailService,
        private readonly DigitalProductVariationService $digitalProductVariationService,
    ) {}

    public function download(int|string $id): JsonResponse
    {
        $orderDetail = $this->orderDetailService->find(id: $id, relations: ['order.customer']);
        $order = $orderDetail?->order;

        if ($order === null) {
            return response()->json([
                'status' => 0,
                'message' => translate('Not found').' !',
            ]);
        }

        if ($order->payment_status !== OrderService::PAYMENT_STATUS_PAID) {
            return response()->json([
                'status' => 0,
                'message' => translate('Payment must be confirmed first').' !!',
            ]);
        }

        if ($order->is_guest) {
            $guestContact = $this->getGuestContact(order: $order);

            return $this->sendDownloadOtp(orderDetail: $orderDetail, email: $guestContact['email'] ?? '', phone: $guestContact['phone'] ?? '');
        }

        if (auth('customer')->check() && auth('customer')->id() == $order->customer?->id) {
            $digitalFile = DigitalFileStorage::orderDetailFile(orderDetail: $orderDetail);

            if ($digitalFile !== null) {
                return response()->json([
                    'status' => 1,
                    'file_path' => DigitalFileStorage::orderFileLink(orderDetailId: $orderDetail->id),
                    'file_name' => $digitalFile['name'],
                ]);
            }

            return response()->json([
                'status' => 0,
                'message' => translate('Not found'),
            ]);
        }

        return $this->sendDownloadOtp(
            orderDetail: $orderDetail,
            email: $order->customer->email ?? '',
            phone: $order->customer->phone ?? '',
        );
    }

    public function downloadFile(Request $request, int|string $id): StreamedResponse|JsonResponse
    {
        $orderDetail = $this->orderDetailService->find(id: $id, relations: ['order.customer']);

        if ($orderDetail?->order === null || (! $request->boolean('preview') && $orderDetail->order->payment_status !== OrderService::PAYMENT_STATUS_PAID)) {
            return response()->json([
                'status' => 0,
                'message' => translate('Payment must be confirmed first').' !!',
            ], 403);
        }

        $digitalFile = DigitalFileStorage::orderDetailFile(orderDetail: $orderDetail);

        if ($digitalFile === null) {
            return $this->fileNotFound();
        }

        return DigitalFileStorage::download(located: $digitalFile);
    }

    public function downloadProductFile(Request $request, int|string $id): StreamedResponse|JsonResponse
    {
        $product = $this->productRetailService->findUnscoped(id: $id, relations: ['retailDetail']);
        $variation = $request->filled('variation')
            ? $this->digitalProductVariationService->findBy(params: ['id' => (int) $request['variation'], 'product_id' => (int) $id], relations: ['storage'])
            : null;

        $digitalFile = match (true) {
            $product === null, $request->filled('variation') && $variation === null => null,
            $variation !== null => DigitalFileStorage::locate(fileName: $variation->file, type: $variation->storage?->firstWhere('key', 'file')?->value),
            default => DigitalFileStorage::locate(fileName: $product->retailDetail?->digital_file_ready, type: $product->retailDetail?->digital_file_ready_storage_type),
        };

        if ($digitalFile === null) {
            return $this->fileNotFound();
        }

        return DigitalFileStorage::download(located: $digitalFile);
    }

    private function fileNotFound(): JsonResponse
    {
        return response()->json([
            'status' => 0,
            'message' => translate('Not found'),
        ], 404);
    }

    public function verifyOtp(DigitalDownloadOtpVerifyRequest $request): JsonResponse
    {
        $orderDetail = $this->orderDetailService->find(id: $request['order_details_id'], relations: ['order.customer']);

        if ($orderDetail?->order === null || $orderDetail->order->payment_status !== OrderService::PAYMENT_STATUS_PAID) {
            return response()->json([
                'status' => 0,
                'message' => translate('Payment must be confirmed first').' !!',
            ]);
        }

        $failure = $this->digitalProductOtpVerificationService->verifyCode(orderDetailId: $orderDetail->id, token: (string) $request['otp']);

        if ($failure === DigitalProductOtpVerificationService::REASON_LOCKED) {
            $remainingTime = CarbonInterval::seconds($this->digitalProductOtpVerificationService->getBlockedSeconds(orderDetailId: $orderDetail->id))->cascade()->forHumans();

            return response()->json([
                'status' => 0,
                'message' => translate('Too many wrong OTP attempts. Please try again after :time', ['time' => $remainingTime]),
            ], 429);
        }

        if ($failure !== null) {
            return response()->json([
                'status' => 0,
                'message' => translate('The OTP is incorrect').' !',
            ]);
        }

        $digitalFile = DigitalFileStorage::orderDetailFile(orderDetail: $orderDetail);

        $this->digitalProductOtpVerificationService->deleteBy(params: ['order_details_id' => $orderDetail->id]);

        if ($digitalFile !== null) {
            return response()->json([
                'status' => 1,
                'file_path' => DigitalFileStorage::orderFileLink(orderDetailId: $orderDetail->id),
                'file_name' => $digitalFile['name'],
                'message' => translate('Verified successfully'),
            ]);
        }

        return response()->json([
            'status' => 0,
            'message' => translate('Not found'),
        ]);
    }

    public function resendOtp(DigitalDownloadOtpResendRequest $request): JsonResponse
    {
        $latestToken = $this->digitalProductOtpVerificationService->findBy(params: ['order_details_id' => $request['order_details_id']]);
        $otpIntervalTime = getWebConfig(name: 'otp_resend_time') ?? 1;

        if ($latestToken !== null && Carbon::parse($latestToken->created_at)->diffInSeconds() < $otpIntervalTime) {
            $remainingTime = CarbonInterval::seconds($otpIntervalTime - Carbon::parse($latestToken->created_at)->diffInSeconds())->cascade()->forHumans();

            return response()->json([
                'status' => 0,
                'time_count' => $remainingTime,
                'message' => translate('Please try again after :time', ['time' => $remainingTime]),
            ]);
        }

        $orderDetail = $this->orderDetailService->find(id: $request['order_details_id'], relations: ['order.customer']);

        if ($orderDetail === null) {
            return response()->json([
                'status' => 0,
                'message' => translate('Not found').' !',
            ]);
        }

        if ($orderDetail->order?->payment_status !== OrderService::PAYMENT_STATUS_PAID) {
            return response()->json([
                'status' => 0,
                'message' => translate('Payment must be confirmed first').' !!',
            ]);
        }

        $contact = $this->getOrderContact(order: $orderDetail->order);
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

        return response()->json([
            'mail_status' => $mailStatus,
            'sms_status' => $smsStatus,
            'status' => $isSent ? 1 : 0,
            'new_time' => $otpIntervalTime,
            'message' => $isSent ? translate(':item sent successfully', ['item' => translate('OTP')]) : $this->otpDeliveryFailedMessage(),
        ]);
    }

    public function index(Request $request): View
    {
        $order = $this->orderService->find(id: $request['order_id'], relations: ['customer', 'orderDetails.product']);
        $orderDetails = $this->orderDetailService->getList(
            dataLimit: 'all',
            relations: ['order.customer', 'product'],
            filters: ['order_id' => $request['order_id']],
        );

        if ($order === null || $order->customer === null || $order->customer['email'] != $request['email']) {
            ToastMagic::warning(translate('Invalid order'));

            return view(themeViewName(key: 'digital_product_download'));
        }

        return view(themeViewName(key: 'digital_product_download'), [
            'order' => $order,
            'orderDetails' => $orderDetails,
            'downloadableLines' => $this->downloadableLines(orderDetails: $orderDetails),
            'isDigitalProductExist' => $this->countDigitalLines(orderDetails: $orderDetails),
            'isDigitalProductReadyCount' => $this->countDownloadableLines(orderDetails: $orderDetails),
        ]);
    }

    private function sendDownloadOtp(Model $orderDetail, ?string $email, ?string $phone): JsonResponse
    {
        $mailConfig = $this->getMailConfig();
        $smsConfigStatus = $this->settingService->hasCachedActiveSmsGateway() ? 1 : 0;

        if (! $mailConfig['status'] && ! $smsConfigStatus) {
            return $this->otpFailedResponse();
        }

        $token = $this->digitalProductOtpVerificationService->generateCode();

        if ($email == '' && $phone == '') {
            return $this->otpFailedResponse();
        }

        $latestToken = $this->digitalProductOtpVerificationService->findLatestByIdentity(orderDetailId: $orderDetail->id, email: $email, phone: $phone);
        $otpIntervalTime = getWebConfig(name: 'otp_resend_time') ?? 1;

        if ($latestToken !== null && Carbon::parse($latestToken->created_at)->diffInSeconds() < $otpIntervalTime) {
            return $this->otpVerifyResponse(
                orderDetailId: $orderDetail->id,
                timeCount: $otpIntervalTime - Carbon::parse($latestToken->created_at)->diffInSeconds(),
            );
        }

        $mailStatus = $mailConfig['status'] == 1
            ? $this->sendOtpMail(email: $email, userName: explode('@', $email)[0], token: $token)
            : 0;

        $smsStatus = $this->sendOtpSms(phone: $phone, token: $token);

        if (! $mailStatus && ! $smsStatus) {
            return $this->otpFailedResponse();
        }

        $this->digitalProductOtpVerificationService->storeTokenForIdentities(
            orderDetailId: $orderDetail->id,
            identities: [$email, $phone],
            token: $token,
        );

        $storedToken = $this->digitalProductOtpVerificationService->findLatestByIdentity(orderDetailId: $orderDetail->id, email: $email, phone: $phone);
        $otpResendTime = getWebConfig(name: 'otp_resend_time') > 0 ? getWebConfig(name: 'otp_resend_time') : 0;
        $resendAvailableAt = Carbon::parse($storedToken->created_at)->addSeconds((int) $otpResendTime);
        $timeCount = $resendAvailableAt > Carbon::now() ? Carbon::now()->diffInSeconds($resendAvailableAt) : 0;

        return $this->otpVerifyResponse(orderDetailId: $orderDetail->id, timeCount: $timeCount);
    }

    private function otpVerifyResponse(int|string $orderDetailId, int|float $timeCount): JsonResponse
    {
        return response()->json([
            'status' => self::OTP_REQUIRED_STATUS,
            'file_path' => '',
            'view' => view(themeViewName(key: 'digital_product_order_otp_verify'), ['orderDetailID' => $orderDetailId, 'time_count' => $timeCount])->render(),
        ]);
    }

    private function otpFailedResponse(): JsonResponse
    {
        return response()->json([
            'status' => self::OTP_REQUIRED_STATUS,
            'file_path' => '',
            'view' => view(themeViewName(key: 'digital_product_order_otp_verify_failed'))->render(),
        ]);
    }

    private function sendOtpSms(?string $phone, int $token): int
    {
        if ($phone === null || $phone === '' || ! $this->settingService->hasCachedActiveSmsGateway()) {
            return 0;
        }

        return $this->isOtpDelivered(event: new OtpSmsEvent(phone: $phone, otp: (string) $token)) ? 1 : 0;
    }

    private function sendOtpMail(?string $email, ?string $userName, int $token): int
    {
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

    private function getGuestContact(Model $order): array
    {
        $address = $order->shipping_address_data ?: $order->billing_address_data;

        return [
            'name' => $address?->contact_person_name ?? null,
            'email' => $address?->email ?? null,
            'phone' => $address?->phone ?? null,
        ];
    }

    private function getOrderContact(?Model $order): array
    {
        if ($order === null) {
            return ['name' => null, 'email' => '', 'phone' => ''];
        }

        if ($order->is_guest) {
            return $this->getGuestContact(order: $order);
        }

        return [
            'name' => $order->customer?->f_name,
            'email' => $order->customer?->email ?? '',
            'phone' => $order->customer?->phone ?? '',
        ];
    }

    private function downloadableLines(Collection $orderDetails): array
    {
        return $orderDetails
            ->mapWithKeys(fn (Model $orderDetail): array => [$orderDetail->id => DigitalFileStorage::orderDetailFile(orderDetail: $orderDetail) !== null])
            ->all();
    }

    private function countDigitalLines(Collection $orderDetails): int
    {
        return $orderDetails->filter(fn (Model $orderDetail) => $orderDetail->product?->product_type == self::PRODUCT_TYPE_DIGITAL)->count();
    }

    private function countDownloadableLines(Collection $orderDetails): int
    {
        return $orderDetails->filter(function (Model $orderDetail): bool {
            if ($orderDetail->product?->product_type != self::PRODUCT_TYPE_DIGITAL) {
                return false;
            }

            $digitalProductType = $orderDetail->product->retailDetail?->digital_product_type;

            return ($digitalProductType == self::DIGITAL_TYPE_READY_AFTER_SELL && $orderDetail->digital_file_after_sell)
                || $digitalProductType == self::DIGITAL_TYPE_READY_PRODUCT;
        })->count();
    }
}

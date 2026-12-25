<?php

namespace App\Traits;

use App\Enums\NotificationUserType;
use App\Models\NotificationMessage;
use App\Models\Order;
use App\Models\ReferralCustomer;
use App\Models\User;
use App\Services\New\PushNotificationService;
use Exception;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

trait PushNotificationTrait
{
    use CommonTrait;

    private const PUSH_POOL_CONCURRENCY = 50;

    private const PUSH_REQUEST_TIMEOUT_SECONDS = 10;

    private const PUSH_TYPE_ACCOUNT_BLOCKED = 'block';

    private const PUSH_TYPE_WALLET_WITHDRAW = 'wallet_withdraw';

    private const PUSH_TYPE_WALLET_WITHDRAW_APPROVED = 'wallet_withdraw_approved';

    private const PUSH_TYPE_WALLET_WITHDRAW_DENIED = 'wallet_withdraw_denied';

    protected function sendOrderNotification(string $key, string $type, object|array $order, object|array $data = []): void
    {
        $businessModule = $order['business_module'] ?? PushNotificationService::MODULE_RETAIL;
        if ($type == 'customer' && ! $order['is_guest']) {
            useContentLanguage($order->customer?->app_language, function (string $lang) use ($key, $order, $data, $businessModule): void {
                $this->pushOrderNotificationToCustomer(key: $key, order: $order, data: $data, businessModule: $businessModule, lang: $lang);
            });
        }

        $getCustomer = $type == 'promoter' && $order->customer?->id ? ReferralCustomer::where('user_id', $order->customer->id)->first() : null;
        if ($getCustomer !== null) {
            $getPromoter = User::where('id', $getCustomer->refer_by)->first();
            useContentLanguage($getPromoter?->app_language, function (string $lang) use ($key, $order, $data, $businessModule, $getPromoter): void {
                $this->pushOrderNotificationToPromoter(key: $key, order: $order, data: $data, businessModule: $businessModule, lang: $lang, promoter: $getPromoter);
            });
        }

        if ($type == 'seller' && $order->seller?->cm_firebase_token) {
            useContentLanguage($order->seller?->app_language, function (string $lang) use ($key, $order, $data, $businessModule): void {
                $this->pushOrderNotificationToSeller(key: $key, order: $order, data: $data, businessModule: $businessModule, lang: $lang);
            });
        }

        if ($type == 'delivery_man') {
            foreach ($this->deliveryManOrderNotificationDeliveries(key: $key, order: $order) as $deliver) {
                $deliver();
            }
        }
    }

    protected function orderNotificationDeliveries(string $key, string $type, object|array $order, object|array $data = []): array
    {
        if ($type !== 'delivery_man') {
            return [$type => fn () => $this->sendOrderNotification(key: $key, type: $type, order: $order, data: $data)];
        }

        return $this->deliveryManOrderNotificationDeliveries(key: $key, order: $order);
    }

    private function deliveryManOrderNotificationDeliveries(string $key, object|array $order): array
    {
        $businessModule = $order['business_module'] ?? PushNotificationService::MODULE_RETAIL;
        $postData = useContentLanguage($order->deliveryMan?->app_language, fn (string $lang): ?array => $this->deliveryManOrderPostData(key: $key, order: $order, businessModule: $businessModule, lang: $lang));

        if ($postData === null) {
            return [];
        }

        $deliveries = [];

        if ($order->delivery_man_id) {
            $deliveries['delivery_man_row'] = fn () => self::add_deliveryman_push_notification($postData, $order->delivery_man_id);
        }

        $fcmTokenDeliveryMan = $order->deliveryMan?->fcm_token;

        if ($fcmTokenDeliveryMan) {
            $deliveries['delivery_man_push'] = fn () => $this->sendPushNotificationToDeviceOrFail(fcmToken: $fcmTokenDeliveryMan, data: $postData);
        }

        return $deliveries;
    }

    private function pushOrderNotificationToCustomer(string $key, object|array $order, object|array $data, string $businessModule, string $lang): void
    {
        $fcmToken = $order->customer?->cm_firebase_token;
        $value = $this->pushNotificationMessage(key: $key, userType: 'customer', lang: $lang, businessModule: $businessModule);
        if ($fcmToken && $value) {
            $value = $this->textVariableDataFormat(value: $value, key: $key, userName: "{$order->customer?->f_name} {$order->customer?->l_name}", shopName: $order->seller?->shop?->name, deliveryManName: "{$order->deliveryMan?->f_name} {$order->deliveryMan?->l_name}", time: now()->diffForHumans(), orderId: $order->id);
            $postData = [
                'title' => translate('Order'),
                'description' => $value,
                'order_id' => $order['id'],
                'order_details_id' => $data['order_details_id'] ?? '',
                'image' => '',
                'type' => 'order',
                'message_key' => $key,
                ...$this->businessModulePayload(businessModule: $businessModule),
            ];
            $this->sendPushNotificationToDeviceOrFail(fcmToken: $fcmToken, data: $postData);
        }
    }

    private function pushOrderNotificationToPromoter(string $key, object|array $order, object|array $data, string $businessModule, string $lang, ?User $promoter): void
    {
        $fcmToken = $promoter?->cm_firebase_token;
        $value = $this->pushNotificationMessage(key: $key, userType: 'customer', lang: $lang, businessModule: $businessModule);
        if ($fcmToken && $value) {
            $value = $this->textVariableDataFormat(value: $value, key: $key, userName: "{$promoter?->f_name} {$promoter?->l_name}", shopName: $order->seller?->shop?->name, deliveryManName: "{$order->deliveryMan?->f_name} {$order->deliveryMan?->l_name}", time: now()->diffForHumans(), orderId: $order->id);
            $postData = [
                'title' => translate('Referral Reward Updates'),
                'description' => $value,
                'order_id' => $order['id'],
                'order_details_id' => $data['order_details_id'] ?? '',
                'image' => '',
                'type' => 'referral_code_used',
                'message_key' => $key,
                ...$this->businessModulePayload(businessModule: $businessModule),
                ...$this->commonBusinessModulePayload(key: $key, userType: 'customer'),
            ];
            $this->sendPushNotificationToDeviceOrFail(fcmToken: $fcmToken, data: $postData);
        }
    }

    private function pushOrderNotificationToSeller(string $key, object|array $order, object|array $data, string $businessModule, string $lang): void
    {
        $value = $this->pushNotificationMessage(key: $key, userType: 'seller', lang: $lang, businessModule: $businessModule);
        if (! $value) {
            return;
        }

        $value = $this->textVariableDataFormat(value: $value, key: $key, userName: "{$order->customer?->f_name} {$order->customer?->l_name}", shopName: $order->seller?->shop?->name, deliveryManName: "{$order->deliveryMan?->f_name} {$order->deliveryMan?->l_name}", time: now()->diffForHumans(), orderId: $order->id);
        $postData = [
            'title' => translate('Order'),
            'description' => $value,
            'order_id' => $order['id'],
            'order_details_id' => $data['order_details_id'] ?? '',
            'image' => '',
            'type' => 'order',
            'message_key' => $key,
            'business_module' => $businessModule,
        ];
        if (isset($data['refund'])) {
            $postData['type'] = 'refund';
            $postData['refund_id'] = $data['refund']['id'];
        }

        $this->sendPushNotificationToDeviceOrFail(fcmToken: $order->seller->cm_firebase_token, data: $postData);
    }

    private function deliveryManOrderPostData(string $key, object|array $order, string $businessModule, string $lang): ?array
    {
        $value = $this->pushNotificationMessage(key: $key, userType: 'delivery_man', lang: $lang, businessModule: $businessModule);
        if (! $value) {
            return null;
        }

        $value = $this->textVariableDataFormat(value: $value, key: $key, userName: "{$order->customer?->f_name} {$order->customer?->l_name}", shopName: $order->seller?->shop?->name, deliveryManName: "{$order->deliveryMan?->f_name} {$order->deliveryMan?->l_name}", time: now()->diffForHumans(), orderId: $order->id);

        return [
            'title' => translate('Order'),
            'description' => $value,
            'order_id' => $order['id'],
            'deliveryman_charge' => usdToDefaultCurrency(amount: $order['deliveryman_charge']) ?? 0,
            'expected_delivery_date' => $order['expected_delivery_date'] ?? '',
            'image' => '',
            'type' => 'order',
            'message_key' => $key,
            'business_module' => $businessModule,
            'order_status' => $order['order_status'],
        ];
    }

    protected function chattingNotification(string $key, string $type, object $userData, object $messageForm): void
    {
        $fcmToken = $type == 'delivery_man' ? $userData?->fcm_token : $userData?->cm_firebase_token;
        if ($fcmToken) {
            useContentLanguage($userData?->app_language, function (string $lang) use ($key, $type, $messageForm, $fcmToken): void {
                $this->pushChattingNotification(key: $key, type: $type, messageForm: $messageForm, fcmToken: $fcmToken, lang: $lang);
            });
        }
    }

    private function pushChattingNotification(string $key, string $type, object $messageForm, string $fcmToken, string $lang): void
    {
        $value = $this->pushNotificationMessage($key, $type, $lang);
        if (! $value) {
            return;
        }

        $value = $this->textVariableDataFormat(
            value: $value,
            key: $key,
            userName: "{$messageForm?->f_name} ",
            shopName: "{$messageForm?->shop?->name}",
            deliveryManName: "{$messageForm?->f_name}",
            time: now()->diffForHumans()
        );
        $messageFromType = match ($key) {
            'message_from_admin' => 'admin',
            'message_from_customer' => 'customer',
            'message_from_seller' => 'seller',
            'message_from_delivery_man' => 'delivery_man',
            default => '',
        };
        $data = [
            'title' => translate('Message'),
            'description' => $value,
            'order_id' => '',
            'image' => '',
            'type' => 'chatting',
            'message_key' => $key,
            'notification_key' => $key,
            'notification_from' => $messageFromType,
            'counterparty_id' => $messageForm?->id,
            ...$this->commonBusinessModulePayload(key: $key, userType: $type),
        ];
        $this->sendChattingPushNotificationToDevice(fcmToken: $fcmToken, data: $data);
    }

    protected function withdrawStatusUpdateNotification(string $key, string $type, string $lang, int $status, string $fcmToken): void
    {
        useContentLanguage($lang, function (string $lang) use ($key, $type, $status, $fcmToken): void {
            $value = $this->pushNotificationMessage($key, $type, $lang);
            if ($value) {
                $data = [
                    'title' => ($status == 1 ? translate('Withdraw request approved') : translate('Withdraw request denied')),
                    'description' => $value,
                    'image' => '',
                    'type' => $this->withdrawStatusPushType(userType: $type, isApproved: $status == 1),
                    'message_key' => $key,
                    ...$this->commonBusinessModulePayload(key: $key, userType: $type),
                ];
                $this->sendPushNotificationToDeviceOrFail(fcmToken: $fcmToken, data: $data);
            }
        });
    }

    private function withdrawStatusPushType(string $userType, bool $isApproved): string
    {
        if ($userType !== NotificationUserType::DELIVERY_MAN) {
            return self::PUSH_TYPE_WALLET_WITHDRAW;
        }

        return $isApproved ? self::PUSH_TYPE_WALLET_WITHDRAW_APPROVED : self::PUSH_TYPE_WALLET_WITHDRAW_DENIED;
    }

    protected function productRequestStatusUpdateNotification(
        string $key,
        string $type,
        string $lang,
        string $fcmToken,
        string $businessModule = PushNotificationService::MODULE_RETAIL,
        ?int $productId = null,
    ): void {
        useContentLanguage($lang, function (string $lang) use ($key, $type, $fcmToken, $businessModule, $productId): void {
            $value = $this->pushNotificationMessage(key: $key, userType: $type, lang: $lang, businessModule: $businessModule);
            if ($value) {
                $data = [
                    'title' => translate($key),
                    'description' => $value,
                    'image' => '',
                    'type' => 'product_request_approved_message',
                    'message_key' => $key,
                    'product_id' => $productId ?? '',
                    'business_module' => $businessModule,
                ];
                $this->sendPushNotificationToDeviceOrFail(fcmToken: $fcmToken, data: $data);
            }
        });
    }

    protected function cashCollectNotification(string $key, string $type, string $lang, float $amount, string $fcmToken): void
    {
        useContentLanguage($lang, function (string $lang) use ($key, $type, $amount, $fcmToken): void {
            $value = $this->pushNotificationMessage($key, $type, $lang);
            if ($value) {
                $formattedAmount = setCurrencySymbol(amount: usdToDefaultCurrency(amount: $amount), currencyCode: getCurrencyCode());
                $data = [
                    'title' => $formattedAmount.' '.translate('Cash deposit'),
                    'description' => $value,
                    'image' => '',
                    'type' => 'wallet',
                    'message_key' => $key,
                    ...$this->commonBusinessModulePayload(key: $key, userType: $type),
                ];
                $this->sendPushNotificationToDeviceOrFail(fcmToken: $fcmToken, data: $data);
            }
        });
    }

    /** @return array{business_module?: string} */
    protected function businessModulePayload(string $businessModule): array
    {
        return $businessModule === PushNotificationService::MODULE_WHOLESALE ? ['business_module' => $businessModule] : [];
    }

    /** @return array{business_module?: string} */
    protected function commonBusinessModulePayload(string $key, string $userType): array
    {
        return $this->isCommonNotificationKey(key: $key, userType: $userType)
            ? ['business_module' => PushNotificationService::MODULE_COMMON]
            : [];
    }

    protected function isCommonNotificationKey(string $key, string $userType): bool
    {
        return in_array($key, PushNotificationService::COMMON_KEYS[$userType] ?? [], true);
    }

    protected function textVariableDataFormat($value, $key = null, $userName = null, $shopName = null, $deliveryManName = null, $time = null, $orderId = null)
    {
        $data = $value;
        if ($data) {
            $order = $orderId ? Order::find($orderId) : null;
            $data = $userName ? str_replace('{userName}', $userName, $data) : $data;
            $data = $shopName ? str_replace('{shopName}', $shopName, $data) : $data;
            $data = $deliveryManName ? str_replace('{deliveryManName}', $deliveryManName, $data) : $data;
            $data = $key == 'expected_delivery_date' ? ($order ? str_replace('{time}', $order->expected_delivery_date, $data) : $data) : ($time ? str_replace('{time}', $time, $data) : $data);
            $data = $orderId ? str_replace('{orderId}', $orderId, $data) : $data;
        }

        return $data;
    }

    protected function pushNotificationMessage(string $key, string $userType, string $lang, string $businessModule = PushNotificationService::MODULE_RETAIL)
    {
        try {
            $notificationKey = [
                'pending' => 'order_pending_message',
                'confirmed' => 'order_confirmation_message',
                'processing' => 'order_processing_message',
                'out_for_delivery' => 'out_for_delivery_message',
                'delivered' => 'order_delivered_message',
                'returned' => 'order_returned_message',
                'failed' => 'order_failed_message',
                'canceled' => 'order_canceled',
                'order_refunded_message' => 'order_refunded_message',
                'refund_request_canceled_message' => 'refund_request_canceled_message',
                'new_order_message' => 'new_order_message',
                'order_edit_message' => 'order_edit_message',
                'order_edit_return_amount_message' => 'order_edit_return_amount_message',
                'new_order_assigned_message' => 'new_order_assigned_message',
                'delivery_man_assign_by_admin_message' => 'delivery_man_assign_by_admin_message',
                'order_rescheduled_message' => 'order_rescheduled_message',
                'expected_delivery_date' => 'expected_delivery_date',
                'message_from_admin' => 'message_from_admin',
                'message_from_seller' => 'message_from_seller',
                'message_from_delivery_man' => 'message_from_delivery_man',
                'message_from_customer' => 'message_from_customer',
                'refund_request_status_changed_by_admin' => 'refund_request_status_changed_by_admin',
                'withdraw_request_status_message' => 'withdraw_request_status_message',
                'cash_collect_by_seller_message' => 'cash_collect_by_seller_message',
                'cash_collect_by_admin_message' => 'cash_collect_by_admin_message',
                'fund_added_by_admin_message' => 'fund_added_by_admin_message',
                'delivery_man_charge' => 'delivery_man_charge',
                'product_request_approved_message' => 'product_request_approved_message',
                'product_request_rejected_message' => 'product_request_rejected_message',
                'customer_block_message' => 'customer_block_message',
                'customer_unblock_message' => 'customer_unblock_message',
                'your_referred_customer_has_been_place_order' => 'your_referred_customer_has_been_place_order',
                'your_referred_customer_order_has_been_delivered' => 'your_referred_customer_order_has_been_delivered',
            ];
            $notificationKeyValue = $notificationKey[$key] ?? $key;
            if ($this->isCommonNotificationKey(key: $notificationKeyValue, userType: $userType)) {
                $businessModule = PushNotificationService::MODULE_COMMON;
            }
            $languages = array_values(array_unique([resolveActiveLanguage(code: $lang), getSystemDefaultLanguage()]));
            $data = NotificationMessage::with(['translations' => function ($query) use ($languages) {
                $query->whereIn('locale', $languages);
            }])->where(['business_module' => $businessModule, 'key' => $notificationKeyValue, 'user_type' => $userType])->first();

            if ($data === null && $businessModule !== PushNotificationService::MODULE_RETAIL) {
                $data = NotificationMessage::with(['translations' => function ($query) use ($languages) {
                    $query->whereIn('locale', $languages);
                }])->where(['business_module' => PushNotificationService::MODULE_RETAIL, 'key' => $notificationKeyValue, 'user_type' => $userType])->first();
            }

            if ($data === null || $data['status'] == 0) {
                return false;
            }

            return $this->translatedNotificationMessage(notificationMessage: $data, languages: $languages);
        } catch (Exception $exception) {
            report($exception);

            return false;
        }
    }

    private function translatedNotificationMessage(NotificationMessage $notificationMessage, array $languages): mixed
    {
        foreach ($languages as $language) {
            $translation = $notificationMessage->translations->first(fn ($row) => $row->locale === $language && filled($row->value));

            if ($translation !== null) {
                return $translation->value;
            }
        }

        return $notificationMessage['message'];
    }

    protected function demoResetNotification(): void
    {
        try {
            $data = [
                'title' => translate('Demo reset alert'),
                'description' => translate('Demo data is being reset to default').'.',
                'image' => '',
                'order_id' => '',
                'type' => 'demo_reset',
            ];
            $this->sendPushNotificationToTopic(data: $data, topic: $data['type']);
        } catch (Throwable $th) {
            info('Failed_to_sent_demo_reset_notification');
        }
    }

    protected function sendPushNotificationToMultipleDevices(array $tokens, array $data): void
    {
        foreach (array_unique(array_filter($tokens)) as $token) {
            $this->sendPushNotificationToDevice($token, $data);
        }
    }

    protected function sendPushNotificationToDevice(string $fcmToken, array $data): bool|string
    {
        return $this->sendNotificationToHttp($this->devicePushMessage(fcmToken: $fcmToken, data: $data));
    }

    protected function sendPushNotificationToDeviceOrFail(string $fcmToken, array $data): void
    {
        $this->sendPushMessageOrFail(message: $this->devicePushMessage(fcmToken: $fcmToken, data: $data));
    }

    protected function sendAccountBlockedPushOrFail(string $fcmToken, string $title, string $body): void
    {
        $this->sendPushMessageOrFail(message: [
            'message' => [
                'token' => $fcmToken,
                'data' => [
                    'type' => self::PUSH_TYPE_ACCOUNT_BLOCKED,
                    'title' => $title,
                    'body' => $body,
                ],
                'notification' => [
                    'title' => $title,
                    'body' => $body,
                ],
                'android' => [
                    'priority' => 'high',
                ],
                'apns' => [
                    'headers' => [
                        'apns-priority' => '10',
                    ],
                    'payload' => [
                        'aps' => [
                            'content-available' => 1,
                            'sound' => 'default',
                        ],
                    ],
                ],
            ],
        ]);
    }

    protected function sendPushMessageOrFail(array $message): void
    {
        if (! $this->hasPushCredentials()) {
            return;
        }

        $response = Http::withToken((string) $this->resolvePushAccessToken())
            ->timeout(self::PUSH_REQUEST_TIMEOUT_SECONDS)
            ->post($this->pushSendEndpoint(), $message);

        if ($response->serverError() || $response->tooManyRequests()) {
            throw new RuntimeException('FCM push failed with status '.$response->status());
        }

        if ($response->clientError()) {
            Log::warning('FCM push was rejected', ['status' => $response->status(), 'error' => $response->json('error.status')]);
        }
    }

    private function pushSendEndpoint(): string
    {
        return 'https://fcm.googleapis.com/v1/projects/'.((array) getWebConfig('push_notification_key'))['project_id'].'/messages:send';
    }

    protected function resolvePushAccessToken(): ?string
    {
        if (! $this->hasPushCredentials()) {
            return null;
        }

        $accessToken = $this->getAccessToken((array) getWebConfig('push_notification_key'));

        if (blank($accessToken)) {
            throw new RuntimeException('FCM access token could not be resolved');
        }

        return $accessToken;
    }

    protected function sendPooledPushNotificationsToDevices(array $deliveries, ?string $accessToken = null): void
    {
        $deliveries = array_values(array_filter($deliveries, fn (array $delivery): bool => filled($delivery['token'] ?? null)));

        if ($deliveries === [] || ! $this->hasPushCredentials()) {
            return;
        }

        $endpoint = $this->pushSendEndpoint();

        try {
            $accessToken ??= (string) $this->resolvePushAccessToken();

            foreach (array_chunk($deliveries, self::PUSH_POOL_CONCURRENCY) as $batch) {
                Http::pool(fn (Pool $pool): array => array_map(
                    fn (array $delivery) => $pool->withToken($accessToken)
                        ->timeout(self::PUSH_REQUEST_TIMEOUT_SECONDS)
                        ->post($endpoint, $this->devicePushMessage(fcmToken: $delivery['token'], data: $delivery['data'])),
                    $batch,
                ));
            }
        } catch (Throwable $exception) {
            Log::error('Pooled FCM push failed', ['deliveries' => count($deliveries), 'error' => $exception->getMessage()]);
        }
    }

    private function devicePushMessage(string $fcmToken, array $data): array
    {
        return [
            'message' => [
                'token' => $fcmToken,
                'data' => [
                    'title' => (string) $data['title'],
                    'body' => (string) $data['description'],
                    'image' => $data['image'],
                    'order_id' => (string) ($data['order_id'] ?? ''),
                    'order_details_id' => (string) ($data['order_details_id'] ?? ''),
                    'refund_id' => (string) ($data['refund_id'] ?? ''),
                    'deliveryman_charge' => (string) ($data['deliveryman_charge'] ?? ''),
                    'expected_delivery_date' => (string) ($data['expected_delivery_date'] ?? ''),
                    'type' => (string) $data['type'],
                    'is_read' => '0',
                    'message_key' => (string) ($data['message_key'] ?? ''),
                    'notification_key' => (string) ($data['notification_key'] ?? ''),
                    'notification_from' => (string) ($data['notification_from'] ?? ''),
                    'auction_id' => (string) ($data['auction_id'] ?? ''),
                    'auction_slug' => (string) ($data['auction_slug'] ?? ''),
                    'auction_product_name' => (string) ($data['auction_product_name'] ?? ''),
                    'auction_product_thumbnail_full_url' => (string) ($data['auction_product_thumbnail_full_url'] ?? ''),
                    'excluded_user_id' => (string) ($data['excluded_user_id'] ?? ''),
                    'recipient_user_id' => (string) ($data['recipient_user_id'] ?? ''),
                    'recipient_type' => (string) ($data['recipient_type'] ?? ''),
                    'business_module' => (string) ($data['business_module'] ?? ''),
                    'order_status' => (string) ($data['order_status'] ?? ''),
                    'product_id' => (string) ($data['product_id'] ?? ''),
                    'campaign_id' => (string) ($data['campaign_id'] ?? ''),
                    'review_id' => (string) ($data['review_id'] ?? ''),
                ],
                'notification' => [
                    'title' => (string) $data['title'],
                    'body' => (string) $data['description'],
                ],
                'apns' => [
                    'payload' => [
                        'aps' => [
                            'sound' => 'default',
                        ],
                    ],
                ],
            ],
        ];
    }

    protected function sendChattingPushNotificationToDevice(string $fcmToken, array $data): void
    {
        $postData = [
            'message' => [
                'token' => $fcmToken,
                'data' => [
                    'title' => (string) $data['title'],
                    'body' => (string) $data['description'],
                    'image' => $data['image'],
                    'order_id' => (string) ($data['order_id'] ?? ''),
                    'refund_id' => (string) ($data['refund_id'] ?? ''),
                    'deliveryman_charge' => (string) ($data['deliveryman_charge'] ?? ''),
                    'expected_delivery_date' => (string) ($data['expected_delivery_date'] ?? ''),
                    'is_read' => '0',
                    'type' => (string) $data['type'],
                    'message_key' => (string) ($data['message_key'] ?? ''),
                    'notification_key' => (string) ($data['notification_key'] ?? ''),
                    'notification_from' => (string) ($data['notification_from'] ?? ''),
                    'counterparty_id' => (string) ($data['counterparty_id'] ?? ''),
                    'business_module' => (string) ($data['business_module'] ?? ''),
                ],
                'notification' => [
                    'title' => (string) $data['title'],
                    'body' => (string) $data['description'],
                ],
                'apns' => [
                    'payload' => [
                        'aps' => [
                            'sound' => 'default',
                        ],
                    ],
                ],
            ],
        ];

        $this->sendPushMessageOrFail(message: $postData);
    }

    protected function sendPushNotificationToTopic(array|object $data, string $topic = 'sixvalley'): bool|string
    {
        $postData = [
            'message' => [
                'topic' => $topic,
                'data' => [
                    'title' => (string) ($data['title'] ?? ''),
                    'body' => (string) ($data['description'] ?? ''),
                    'image' => $data['image'] ?? '',
                    'order_id' => (string) ($data['order_id'] ?? ''),
                    'type' => (string) ($data['type'] ?? ''),
                    'message_key' => (string) ($data['message_key'] ?? ''),
                    'excluded_user_id' => (string) ($data['excluded_user_id'] ?? ''),
                    'auction_id' => (string) ($data['auction_id'] ?? ''),
                    'auction_slug' => (string) ($data['auction_slug'] ?? ''),
                    'auction_product_name' => (string) ($data['auction_product_name'] ?? ''),
                    'auction_product_thumbnail_full_url' => (string) ($data['auction_product_thumbnail_full_url'] ?? ''),
                    'business_module' => (string) ($data['business_module'] ?? ''),
                    'is_read' => '0',
                ],
                'notification' => [
                    'title' => (string) ($data['title'] ?? ''),
                    'body' => (string) ($data['description'] ?? ''),
                ],
                'android' => [
                    'priority' => 'high',
                ],
                'webpush' => [
                    'headers' => [
                        'Urgency' => 'high',
                    ],
                ],
                'apns' => [
                    'headers' => [
                        'apns-priority' => '10',
                    ],
                    'payload' => [
                        'aps' => [
                            'sound' => 'default',
                        ],
                    ],
                ],
            ],
        ];

        return $this->sendNotificationToHttp($postData);
    }

    protected function hasPushCredentials(): bool
    {
        $key = (array) getWebConfig('push_notification_key');

        return ! empty($key['project_id']) && ! empty($key['client_email']) && ! empty($key['private_key']);
    }

    protected function isPushDelivered(mixed $response): bool
    {
        $body = $response instanceof Response ? $response->body() : $response;
        $decoded = is_string($body) ? json_decode($body, true) : null;

        if (is_array($decoded) && isset($decoded['name']) && ! isset($decoded['error'])) {
            return true;
        }

        Log::warning('FCM push was not delivered', ['response' => $body]);

        return false;
    }

    protected function sendNotificationToHttp(?array $data): bool|string|null
    {
        try {
            if (! $this->hasPushCredentials()) {
                return false;
            }

            $key = (array) getWebConfig('push_notification_key');

            return Http::withHeaders([
                'Authorization' => 'Bearer '.$this->getAccessToken($key),
                'Content-Type' => 'application/json',
            ])->post('https://fcm.googleapis.com/v1/projects/'.$key['project_id'].'/messages:send', $data);
        } catch (Exception $exception) {
            report($exception);

            return false;
        }
    }

    protected function getAccessToken($key): ?string
    {
        $cacheKey = 'fcm_access_token_'.md5((string) ($key['client_email'] ?? ''));

        return Cache::remember($cacheKey, 3300, fn (): ?string => app(PushNotificationService::class)->requestFcmAccessToken(serviceAccount: (array) $key)['token']);
    }
}

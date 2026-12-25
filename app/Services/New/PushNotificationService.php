<?php

namespace App\Services\New;

use App\Enums\ConnectionTestOutcome;
use App\Enums\NotificationUserType;
use App\Traits\ConnectionTestCheckTrait;
use Exception;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class PushNotificationService
{
    use ConnectionTestCheckTrait;

    public const CHECK_SERVICE_ACCOUNT = 'service_account';

    public const CHECK_ACCESS_TOKEN = 'access_token';

    public const CHECK_MESSAGING = 'messaging';

    public const CHECK_PROJECT_ID = 'project_id';

    private const OAUTH_TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const FCM_SEND_URL = 'https://fcm.googleapis.com/v1/projects/%s/messages:send';

    private const FCM_SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private const JWT_BEARER_GRANT = 'urn:ietf:params:oauth:grant-type:jwt-bearer';

    private const ACCESS_TOKEN_LIFETIME_SECONDS = 3600;

    private const CONNECTION_TEST_TOPIC = 'connection-test';

    private const SERVICE_ACCOUNT_REQUIRED_KEYS = ['project_id', 'client_email', 'private_key'];

    public const MODULE_RETAIL = 'retail';

    public const MODULE_WHOLESALE = 'wholesale';

    public const MODULE_AUCTION = 'auction';

    public const MODULE_COMMON = 'common';

    public const COMMON_KEYS = [
        NotificationUserType::CUSTOMER => [
            'message_from_delivery_man',
            'message_from_admin',
            'message_from_seller',
            'fund_added_by_admin_message',
            'your_referred_customer_has_been_place_order',
            'your_referred_customer_order_has_been_delivered',
        ],
        NotificationUserType::SELLER => [
            'withdraw_request_status_message',
            'message_from_customer',
            'message_from_delivery_man',
        ],
        NotificationUserType::DELIVERY_MAN => [
            'message_from_seller',
            'message_from_admin',
            'message_from_customer',
            'cash_collect_by_admin_message',
            'cash_collect_by_seller_message',
            'withdraw_request_status_message',
        ],
    ];

    private const WHOLESALE_ONLY_CUSTOMER_KEYS = [
        'refund_request_message',
        'refund_request_approved_message',
        'order_payment_confirmed_message',
    ];

    private const WHOLESALE_ONLY_SELLER_KEYS = [
        'order_confirmation_message',
        'order_processing_message',
        'out_for_delivery_message',
        'order_returned_message',
        'order_failed_message',
        'order_payment_confirmed_message',
        'campaign_join_request_approved_message',
        'campaign_join_request_denied_message',
        'new_product_review_message',
    ];

    private const WHOLESALE_ONLY_DELIVERY_MAN_KEYS = [
        'order_processing_message',
        'out_for_delivery_message',
        'order_delivered_message',
        'order_paused_message',
        'order_resumed_message',
        'order_payment_confirmed_message',
    ];

    public const DEFAULT_MESSAGES = [
        'new_order_assigned_message' => 'New order {orderId} has been assigned to you',
    ];

    private const FIREBASE_CONFIG_FILES = [
        'firebase-messaging-sw-config.js',
        'public/firebase-messaging-sw-config.js',
    ];

    private const FIREBASE_CONFIG_KEYS = ['apiKey', 'authDomain', 'projectId', 'storageBucket', 'messagingSenderId', 'appId', 'measurementId'];

    /** @return array<int, string> */
    public function getMessageKeyData(string $businessModule, string $userType): array
    {
        $map = match ($businessModule) {
            self::MODULE_WHOLESALE => $this->wholesaleKeyMap(),
            self::MODULE_AUCTION => $this->auctionKeyMap(),
            self::MODULE_COMMON => self::COMMON_KEYS,
            default => $this->retailKeyMap(),
        };

        return $map[$userType] ?? [];
    }

    /** @return array<int, string> */
    public function getAvailableUserTypes(string $businessModule): array
    {
        return array_values(array_filter(
            NotificationUserType::values(),
            fn (string $userType) => ! empty($this->getMessageKeyData($businessModule, $userType))
        ));
    }

    /** @return array<string, array{token: string, suffix: ?string}> */
    public function getMessageLabels(string $businessModule, string $userType): array
    {
        if ($businessModule === self::MODULE_AUCTION) {
            return $this->auctionLabelOverrides($userType);
        }

        if ($userType === NotificationUserType::CUSTOMER) {
            return [
                'out_for_delivery_message' => ['token' => 'order_out_for_delivery_message', 'suffix' => null],
                'order_canceled' => ['token' => 'order_canceled_message', 'suffix' => null],
            ];
        }

        return [];
    }

    public function getDefaultMessage(string $key): string
    {
        $auctionDefaults = [
            'auction_went_live' => 'The auction you joined is now live! Start bidding now.',
            'auction_outbid' => 'You have been outbid. Place a higher bid to stay in the lead.',
            'auction_won' => 'Congratulations! You have won the auction. Proceed to claim your item.',
            'auction_participation_payment_verified' => 'Your participation payment has been verified. You can now place bids.',
            'auction_claim_payment_verified' => 'Your claim payment has been verified. Your item will be prepared for delivery.',
            'auction_commission_payment_verified' => 'Your commission payment has been verified.',
            'auction_delivery_ready' => 'Your auction item is ready for delivery.',
            'auction_delivery_on_the_way' => 'Your auction item is on the way.',
            'auction_delivered' => 'Your auction item has been delivered.',
            'auction_claim_expired' => 'Your claim time for this auction has expired.',
            'auction_next_bidder' => 'You are now eligible to claim this auction. Claim before the time runs out.',
            'auction_approved' => 'Your auction product has been approved. It will go live on the scheduled date.',
            'auction_denied' => 'Your auction product has been denied. Please review the feedback and resubmit.',
            'auction_expired_result' => 'Your auction has ended. Check the result in your dashboard.',
            'auction_new_participation' => 'A new participant has joined your auction.',
            'auction_new_bid' => 'A new bid has been placed on your auction.',
            'auction_item_claimed' => 'The winner has claimed your auction item.',
            'auction_claim_payment_verified_owner' => 'The winner\'s claim payment for your auction item has been verified.',
            'auction_withdrawal_approved' => 'Your withdrawal request has been approved.',
            'auction_withdrawal_rejected' => 'Your withdrawal request has been rejected.',
            'auction_refunded_to_wallet' => 'Your auction payment has been refunded to your wallet.',
        ];

        return $auctionDefaults[$key] ?? self::DEFAULT_MESSAGES[$key] ?? ('customize your '.str_replace('_', ' ', $key).' message');
    }

    public function firebaseConfigFileGenerate(array $config): void
    {
        $webConfig = [];

        foreach (self::FIREBASE_CONFIG_KEYS as $key) {
            $webConfig[$key] = (string) ($config[$key] ?? '');
        }

        $fileContent = 'self.firebaseMessagingConfig = '.json_encode($webConfig, JSON_UNESCAPED_SLASHES).';'.PHP_EOL;

        foreach (self::FIREBASE_CONFIG_FILES as $file) {
            $this->writeToFile(base_path($file), $fileContent);
        }
    }

    /** @return array<string, array<int, string>> */
    private function retailKeyMap(): array
    {
        return [
            NotificationUserType::CUSTOMER => [
                'order_pending_message',
                'order_confirmation_message',
                'order_processing_message',
                'out_for_delivery_message',
                'order_delivered_message',
                'order_returned_message',
                'order_failed_message',
                'order_canceled',
                'order_refunded_message',
                'refund_request_canceled_message',
                'order_edit_message',
                'order_edit_return_amount_message',
            ],
            NotificationUserType::SELLER => [
                'new_order_message',
                'refund_request_message',
                'order_edit_message',
                'order_edit_due_payment_message',
                'delivery_man_assign_by_admin_message',
                'order_delivered_message',
                'order_canceled',
                'order_refunded_message',
                'refund_request_canceled_message',
                'refund_request_status_changed_by_admin',
                'product_request_approved_message',
                'product_request_rejected_message',
            ],
            NotificationUserType::DELIVERY_MAN => [
                'new_order_assigned_message',
                'expected_delivery_date',
                'delivery_man_charge',
                'order_canceled',
                'order_rescheduled_message',
                'order_edit_message',
            ],
        ];
    }

    /** @return array<string, array<int, string>> */
    private function wholesaleKeyMap(): array
    {
        $wholesaleOnlyKeys = [
            NotificationUserType::CUSTOMER => self::WHOLESALE_ONLY_CUSTOMER_KEYS,
            NotificationUserType::SELLER => self::WHOLESALE_ONLY_SELLER_KEYS,
            NotificationUserType::DELIVERY_MAN => self::WHOLESALE_ONLY_DELIVERY_MAN_KEYS,
        ];
        $map = $this->retailKeyMap();

        foreach ($map as $userType => $keys) {
            $map[$userType] = array_values(array_unique(array_merge(
                $keys,
                $wholesaleOnlyKeys[$userType] ?? [],
            )));
        }

        return $map;
    }

    /** @return array<string, array<int, string>> */
    private function auctionKeyMap(): array
    {
        $ownerKeys = [
            'auction_expired_result',
            'auction_new_participation',
            'auction_new_bid',
            'auction_item_claimed',
            'auction_claim_payment_verified_owner',
            'auction_withdrawal_approved',
            'auction_withdrawal_rejected',
            'auction_refunded_to_wallet',
        ];

        $vendorKeys = array_merge($ownerKeys, [
            'auction_approved',
            'auction_denied',
            'auction_expired_result',
            'auction_new_participation',
            'auction_new_bid',
            'auction_item_claimed',
            'auction_claim_payment_verified_owner',
            'auction_withdrawal_approved',
            'auction_withdrawal_rejected',
        ]);

        return [
            NotificationUserType::CUSTOMER => array_merge([
                'auction_went_live',
                'auction_outbid',
                'auction_won',
                'auction_participation_payment_verified',
                'auction_claim_payment_verified',
                'auction_commission_payment_verified',
                'auction_delivery_ready',
                'auction_delivery_on_the_way',
                'auction_delivered',
                'auction_claim_expired',
                'auction_next_bidder',
                'auction_approved',
                'auction_denied',
                'auction_expired_result',
                'auction_new_participation',
                'auction_new_bid',
                'auction_item_claimed',
                'auction_claim_payment_verified_owner',
                'auction_withdrawal_approved',
                'auction_withdrawal_rejected',
                'auction_refunded_to_wallet',
            ], $ownerKeys),
            NotificationUserType::SELLER => $vendorKeys,
        ];
    }

    /** @return array<string, array{token: string, suffix: ?string}> */
    private function auctionLabelOverrides(string $userType): array
    {
        $bidderKeys = [
            'auction_went_live', 'auction_outbid', 'auction_won',
            'auction_participation_payment_verified', 'auction_claim_payment_verified',
            'auction_commission_payment_verified', 'auction_delivery_ready',
            'auction_delivery_on_the_way', 'auction_delivered',
        ];

        $labels = [];
        foreach ($this->auctionKeyMap()[$userType] ?? [] as $key) {
            $labels[$key] = [
                'token' => $key,
                'suffix' => in_array($key, $bidderKeys, true) ? 'Bidder' : 'Owner',
            ];
        }

        return $labels;
    }

    private function writeToFile(string $filePath, string $fileContent): void
    {
        if (! file_exists($filePath) && file_put_contents($filePath, '') === false) {
            throw new Exception("Failed to create file: $filePath");
        }

        if (! is_writable($filePath)) {
            throw new Exception("File exists but is not writable: $filePath");
        }

        if (file_put_contents($filePath, $fileContent, LOCK_EX) === false) {
            throw new Exception("Failed to write to file: $filePath");
        }
    }

    /** @return array{token: ?string, reason: ?string} */
    public function requestFcmAccessToken(array $serviceAccount): array
    {
        $privateKey = openssl_pkey_get_private((string) ($serviceAccount['private_key'] ?? ''));

        if ($privateKey === false) {
            return ['token' => null, 'reason' => ConnectionTestOutcome::REASON_INVALID_FORMAT];
        }

        $unsignedJwt = $this->base64UrlEncode(value: json_encode(['alg' => 'RS256', 'typ' => 'JWT']))
            .'.'.$this->base64UrlEncode(value: json_encode([
                'iss' => $serviceAccount['client_email'] ?? '',
                'scope' => self::FCM_SCOPE,
                'aud' => self::OAUTH_TOKEN_URL,
                'exp' => time() + self::ACCESS_TOKEN_LIFETIME_SECONDS,
                'iat' => time(),
            ]));

        if (! openssl_sign($unsignedJwt, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            return ['token' => null, 'reason' => ConnectionTestOutcome::REASON_INVALID_FORMAT];
        }

        try {
            $response = Http::connectTimeout(ConnectionTestOutcome::CONNECT_TIMEOUT_SECONDS)
                ->timeout(ConnectionTestOutcome::REQUEST_TIMEOUT_SECONDS)
                ->asForm()
                ->post(self::OAUTH_TOKEN_URL, [
                    'grant_type' => self::JWT_BEARER_GRANT,
                    'assertion' => $unsignedJwt.'.'.$this->base64UrlEncode(value: $signature),
                ]);
        } catch (ConnectionException) {
            return ['token' => null, 'reason' => ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE];
        }

        $token = $response->json('access_token');

        if (is_string($token) && $token !== '') {
            return ['token' => $token, 'reason' => null];
        }

        return [
            'token' => null,
            'reason' => $response->serverError() ? ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE : ConnectionTestOutcome::REASON_INVALID_CREDENTIALS,
        ];
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    public function testFirebaseConnection(string $serviceAccountJson, ?string $webProjectId): array
    {
        $serviceAccount = json_decode($serviceAccountJson, true);

        if (! $this->isServiceAccount(serviceAccount: $serviceAccount)) {
            return $this->firebaseTestResult(reason: ConnectionTestOutcome::REASON_INVALID_FORMAT, failedCheck: self::CHECK_SERVICE_ACCOUNT);
        }

        $accessToken = $this->requestFcmAccessToken(serviceAccount: $serviceAccount);

        if ($accessToken['token'] === null) {
            $failedCheck = $accessToken['reason'] === ConnectionTestOutcome::REASON_INVALID_FORMAT ? self::CHECK_SERVICE_ACCOUNT : self::CHECK_ACCESS_TOKEN;

            return $this->firebaseTestResult(reason: (string) $accessToken['reason'], failedCheck: $failedCheck);
        }

        $messagingReason = $this->validateFcmMessage(accessToken: $accessToken['token'], projectId: (string) $serviceAccount['project_id']);

        if ($messagingReason !== null) {
            return $this->firebaseTestResult(reason: $messagingReason, failedCheck: self::CHECK_MESSAGING);
        }

        $result = $this->firebaseTestResult(reason: null, failedCheck: null);

        $result['checks'][self::CHECK_PROJECT_ID] = match (true) {
            blank($webProjectId) => ConnectionTestOutcome::STATE_NOT_CHECKED,
            trim((string) $webProjectId) === $serviceAccount['project_id'] => ConnectionTestOutcome::STATE_PASSED,
            default => ConnectionTestOutcome::STATE_WARNING,
        };

        return $result;
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    private function firebaseTestResult(?string $reason, ?string $failedCheck): array
    {
        return $this->orderedConnectionTestResult(
            checkOrder: [self::CHECK_SERVICE_ACCOUNT, self::CHECK_ACCESS_TOKEN, self::CHECK_MESSAGING, self::CHECK_PROJECT_ID],
            reason: $reason,
            failedCheck: $failedCheck,
        );
    }

    private function isServiceAccount(mixed $serviceAccount): bool
    {
        if (! is_array($serviceAccount) || ($serviceAccount['type'] ?? null) !== 'service_account') {
            return false;
        }

        foreach (self::SERVICE_ACCOUNT_REQUIRED_KEYS as $key) {
            if (! is_string($serviceAccount[$key] ?? null) || trim($serviceAccount[$key]) === '') {
                return false;
            }
        }

        return true;
    }

    private function validateFcmMessage(string $accessToken, string $projectId): ?string
    {
        try {
            $response = Http::connectTimeout(ConnectionTestOutcome::CONNECT_TIMEOUT_SECONDS)
                ->timeout(ConnectionTestOutcome::REQUEST_TIMEOUT_SECONDS)
                ->withToken($accessToken)
                ->post(sprintf(self::FCM_SEND_URL, rawurlencode($projectId)), [
                    'validate_only' => true,
                    'message' => [
                        'topic' => self::CONNECTION_TEST_TOPIC,
                        'notification' => ['title' => 'Connection test', 'body' => 'Connection test'],
                    ],
                ]);
        } catch (ConnectionException) {
            return ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE;
        }

        return $response->successful() ? null : $this->fcmFailureReason(response: $response);
    }

    private function fcmFailureReason(Response $response): string
    {
        if ($response->status() === 403) {
            $reasons = array_column((array) $response->json('error.details', []), 'reason');

            return in_array('SERVICE_DISABLED', $reasons, true)
                ? ConnectionTestOutcome::REASON_API_DISABLED
                : ConnectionTestOutcome::REASON_PERMISSION_DENIED;
        }

        return match (true) {
            $response->status() === 401 => ConnectionTestOutcome::REASON_INVALID_CREDENTIALS,
            $response->status() === 404 => ConnectionTestOutcome::REASON_NOT_FOUND,
            $response->status() === 429 => ConnectionTestOutcome::REASON_QUOTA_EXCEEDED,
            $response->serverError() => ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE,
            default => ConnectionTestOutcome::REASON_UNKNOWN,
        };
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}

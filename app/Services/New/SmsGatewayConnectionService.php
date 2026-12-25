<?php

namespace App\Services\New;

use App\Enums\ConnectionTestOutcome;
use App\Traits\ConnectionTestCheckTrait;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;

class SmsGatewayConnectionService
{
    use ConnectionTestCheckTrait;

    public const CHECK_CREDENTIALS = 'credentials';

    public const CHECK_MESSAGING_SERVICE = 'messaging_service';

    public const CHECK_BALANCE = 'balance';

    public const CHECK_FIELDS = 'fields';

    public const CHECK_PROVIDER = 'provider';

    public const GATEWAY_TWILIO = 'twilio';

    public const GATEWAY_NEXMO = 'nexmo';

    public const GATEWAY_TWO_FACTOR = '2factor';

    public const GATEWAY_MSG91 = 'msg91';

    public const GATEWAY_RELEANS = 'releans';

    public const GATEWAY_ALPHANET = 'alphanet_sms';

    public const CREDENTIAL_FIELDS = [
        self::GATEWAY_TWILIO => ['sid', 'token', 'messaging_service_sid'],
        self::GATEWAY_NEXMO => ['api_key', 'api_secret'],
        self::GATEWAY_TWO_FACTOR => ['api_key'],
        self::GATEWAY_MSG91 => ['auth_key', 'template_id'],
        self::GATEWAY_RELEANS => ['api_key'],
        self::GATEWAY_ALPHANET => ['api_key'],
    ];

    private const FORMAT_ONLY_GATEWAYS = [self::GATEWAY_TWO_FACTOR, self::GATEWAY_MSG91, self::GATEWAY_RELEANS];

    private const TWILIO_ACCOUNT_URL = 'https://api.twilio.com/2010-04-01/Accounts/%s.json';

    private const TWILIO_MESSAGING_SERVICE_URL = 'https://messaging.twilio.com/v1/Services/%s';

    private const TWILIO_ACTIVE_STATUS = 'active';

    private const NEXMO_BALANCE_URL = 'https://rest.nexmo.com/account/get-balance';

    private const ALPHANET_BALANCE_URL = 'https://api.sms.net.bd/user/balance/';

    private const ALPHANET_SUCCESS_ERROR_CODE = 0;

    public function isFormatOnlyGateway(string $gateway): bool
    {
        return in_array($gateway, self::FORMAT_ONLY_GATEWAYS, true);
    }

    /**
     * @param  array<string, string>  $credentials
     * @return array{connected: bool, reason: ?string, checks: array<string, string>}
     */
    public function testGateway(string $gateway, array $credentials): array
    {
        if ($this->isFormatOnlyGateway(gateway: $gateway)) {
            return [
                'connected' => true,
                'reason' => null,
                'checks' => [self::CHECK_FIELDS => ConnectionTestOutcome::STATE_PASSED, self::CHECK_PROVIDER => ConnectionTestOutcome::STATE_WARNING],
            ];
        }

        try {
            return match ($gateway) {
                self::GATEWAY_TWILIO => $this->testTwilio(credentials: $credentials),
                self::GATEWAY_NEXMO => $this->balanceTestResult(
                    response: $this->connectionTestClient()->get(self::NEXMO_BALANCE_URL, [
                        'api_key' => $credentials['api_key'],
                        'api_secret' => $credentials['api_secret'],
                    ]),
                    isAccepted: fn (Response $response): bool => $response->successful() && is_numeric($response->json('value')),
                    balance: fn (Response $response): float => (float) $response->json('value'),
                ),
                self::GATEWAY_ALPHANET => $this->balanceTestResult(
                    response: $this->connectionTestClient()->get(self::ALPHANET_BALANCE_URL, ['api_key' => $credentials['api_key']]),
                    isAccepted: fn (Response $response): bool => $response->successful() && is_numeric($response->json('error')) && (int) $response->json('error') === self::ALPHANET_SUCCESS_ERROR_CODE,
                    balance: fn (Response $response): float => (float) $response->json('data.balance'),
                ),
            };
        } catch (ConnectionException) {
            return $this->orderedConnectionTestResult(
                checkOrder: $this->checkOrder(gateway: $gateway),
                reason: ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE,
                failedCheck: self::CHECK_CREDENTIALS,
            );
        }
    }

    /**
     * @param  array<string, string>  $credentials
     * @return array{connected: bool, reason: ?string, checks: array<string, string>}
     */
    private function testTwilio(array $credentials): array
    {
        $checkOrder = $this->checkOrder(gateway: self::GATEWAY_TWILIO);
        $client = $this->connectionTestClient()->withBasicAuth($credentials['sid'], $credentials['token']);
        $account = $client->get(sprintf(self::TWILIO_ACCOUNT_URL, rawurlencode($credentials['sid'])));

        if (! $account->successful()) {
            $reason = $account->status() === 404 ? ConnectionTestOutcome::REASON_INVALID_CREDENTIALS : $this->httpFailureReason(response: $account);

            return $this->orderedConnectionTestResult(checkOrder: $checkOrder, reason: $reason, failedCheck: self::CHECK_CREDENTIALS);
        }

        if ($account->json('status') !== self::TWILIO_ACTIVE_STATUS) {
            return $this->orderedConnectionTestResult(checkOrder: $checkOrder, reason: ConnectionTestOutcome::REASON_PERMISSION_DENIED, failedCheck: self::CHECK_CREDENTIALS);
        }

        $messagingService = $client->get(sprintf(self::TWILIO_MESSAGING_SERVICE_URL, rawurlencode($credentials['messaging_service_sid'])));

        return $this->orderedConnectionTestResult(
            checkOrder: $checkOrder,
            reason: $messagingService->successful() ? null : $this->httpFailureReason(response: $messagingService),
            failedCheck: self::CHECK_MESSAGING_SERVICE,
        );
    }

    /** @return array{connected: bool, reason: ?string, checks: array<string, string>} */
    private function balanceTestResult(Response $response, callable $isAccepted, callable $balance): array
    {
        $checkOrder = [self::CHECK_CREDENTIALS, self::CHECK_BALANCE];

        if (! $isAccepted($response)) {
            $reason = $response->serverError() ? ConnectionTestOutcome::REASON_PROVIDER_UNAVAILABLE : ConnectionTestOutcome::REASON_INVALID_CREDENTIALS;

            return $this->orderedConnectionTestResult(checkOrder: $checkOrder, reason: $reason, failedCheck: self::CHECK_CREDENTIALS);
        }

        $result = $this->orderedConnectionTestResult(checkOrder: $checkOrder);

        if ($balance($response) <= 0) {
            $result['checks'][self::CHECK_BALANCE] = ConnectionTestOutcome::STATE_WARNING;
        }

        return $result;
    }

    /** @return array<int, string> */
    private function checkOrder(string $gateway): array
    {
        return $gateway === self::GATEWAY_TWILIO
            ? [self::CHECK_CREDENTIALS, self::CHECK_MESSAGING_SERVICE]
            : [self::CHECK_CREDENTIALS, self::CHECK_BALANCE];
    }
}

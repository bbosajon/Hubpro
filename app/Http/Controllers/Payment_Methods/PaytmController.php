<?php

namespace App\Http\Controllers\Payment_Methods;

use App\Models\PaymentRequest;
use App\Services\New\PaymentRequestService;
use App\Traits\Processor;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;

class PaytmController extends Controller
{
    use Processor;

    private const PAYMENT_METHOD = 'paytm';

    private const CONNECT_TIMEOUT_SECONDS = 5;

    private const REQUEST_TIMEOUT_SECONDS = 30;

    private mixed $config_values;

    public function __construct(private readonly PaymentRequestService $paymentRequestService)
    {
        $config = $this->payment_config('paytm', 'payment_config');
        if (! is_null($config) && $config->mode == 'live') {
            $this->config_values = json_decode($config->live_values);
        } elseif (! is_null($config) && $config->mode == 'test') {
            $this->config_values = json_decode($config->test_values);
        }
        if (isset($config)) {

            $PAYTM_STATUS_QUERY_NEW_URL = 'https://securestage.paytmpayments.com/merchant-status/getTxnStatus';
            $PAYTM_TXN_URL = 'https://securestage.paytmpayments.com/theia/processTransaction';

            if ($config->mode == 'live') {
                $PAYTM_STATUS_QUERY_NEW_URL = 'https://secure.paytmpayments.com/merchant-status/getTxnStatus';
                $PAYTM_TXN_URL = 'https://secure.paytmpayments.com/theia/processTransaction';
            }

            $config = [
                'PAYTM_ENVIRONMENT' => ($config->mode == 'test') ? 'TEST' : 'PROD',
                'PAYTM_MERCHANT_KEY' => envFileValue('PAYTM_MERCHANT_KEY', $this->config_values->merchant_key),
                'PAYTM_MERCHANT_MID' => envFileValue('PAYTM_MERCHANT_MID', $this->config_values->merchant_id),
                'PAYTM_MERCHANT_WEBSITE' => envFileValue('PAYTM_MERCHANT_WEBSITE', $this->config_values->merchant_website_link),
                'PAYTM_REFUND_URL' => envFileValue('PAYTM_REFUND_URL', $this->config_values->refund_url ?? ''),
                'PAYTM_STATUS_QUERY_URL' => envFileValue('PAYTM_STATUS_QUERY_URL', $PAYTM_STATUS_QUERY_NEW_URL),
                'PAYTM_STATUS_QUERY_NEW_URL' => envFileValue('PAYTM_STATUS_QUERY_NEW_URL', $PAYTM_STATUS_QUERY_NEW_URL),
                'PAYTM_TXN_URL' => envFileValue('PAYTM_TXN_URL', $PAYTM_TXN_URL),
            ];

            Config::set('paytm_config', $config);
        }
    }

    public function encrypt_e($input, $ky): bool|string
    {
        $key = html_entity_decode($ky);
        $iv = '@@@@&&&&####$$$$';
        $data = openssl_encrypt($input, 'AES-128-CBC', $key, 0, $iv);

        return $data;
    }

    public function decrypt_e($crypt, $ky): bool|string
    {
        $key = html_entity_decode($ky);
        $iv = '@@@@&&&&####$$$$';
        $data = openssl_decrypt($crypt, 'AES-128-CBC', $key, 0, $iv);

        return $data;
    }

    public function generateSalt_e($length): string
    {
        $random = '';
        srand((float) microtime() * 1000000);

        $data = 'AbcDE123IJKLMN67QRSTUVWXYZ';
        $data .= 'aBCdefghijklmn123opq45rs67tuv89wxyz';
        $data .= '0FGH45OP89';

        for ($i = 0; $i < $length; $i++) {
            $random .= substr($data, (rand() % (strlen($data))), 1);
        }

        return $random;
    }

    public function checkString_e($value)
    {
        if ($value == 'null') {
            $value = '';
        }

        return $value;
    }

    public function getChecksumFromArray($arrayList, $key, $sort = 1): bool|string
    {
        if ($sort != 0) {
            ksort($arrayList);
        }
        $str = $this->getArray2Str($arrayList);
        $salt = $this->generateSalt_e(4);
        $finalString = $str.'|'.$salt;
        $hash = hash('sha256', $finalString);
        $hashString = $hash.$salt;
        $checksum = $this->encrypt_e($hashString, $key);

        return $checksum;
    }

    public function getChecksumFromString($str, $key): bool|string
    {

        $salt = $this->generateSalt_e(4);
        $finalString = $str.'|'.$salt;
        $hash = hash('sha256', $finalString);
        $hashString = $hash.$salt;
        $checksum = $this->encrypt_e($hashString, $key);

        return $checksum;
    }

    public function verifychecksum_e($arrayList, $key, $checksumvalue): string
    {
        $arrayList = $this->removeCheckSumParam($arrayList);
        ksort($arrayList);
        $str = $this->getArray2StrForVerify($arrayList);
        $paytm_hash = $this->decrypt_e($checksumvalue, $key);
        $salt = substr($paytm_hash, -4);

        $finalString = $str.'|'.$salt;

        $website_hash = hash('sha256', $finalString);
        $website_hash .= $salt;

        $validFlag = 'FALSE';
        if (is_string($paytm_hash) && hash_equals($website_hash, $paytm_hash)) {
            $validFlag = 'TRUE';
        } else {
            $validFlag = 'FALSE';
        }

        return $validFlag;
    }

    public function verifychecksum_eFromStr($str, $key, $checksumvalue): string
    {
        $paytm_hash = $this->decrypt_e($checksumvalue, $key);
        $salt = substr($paytm_hash, -4);

        $finalString = $str.'|'.$salt;

        $website_hash = hash('sha256', $finalString);
        $website_hash .= $salt;

        $validFlag = 'FALSE';
        if (is_string($paytm_hash) && hash_equals($website_hash, $paytm_hash)) {
            $validFlag = 'TRUE';
        } else {
            $validFlag = 'FALSE';
        }

        return $validFlag;
    }

    public function getArray2Str($arrayList): string
    {
        $findme = 'REFUND';
        $findmepipe = '|';
        $paramStr = '';
        $flag = 1;
        foreach ($arrayList as $key => $value) {
            $pos = strpos($value, $findme);
            $pospipe = strpos($value, $findmepipe);
            if ($pos !== false || $pospipe !== false) {
                continue;
            }

            if ($flag) {
                $paramStr .= $this->checkString_e($value);
                $flag = 0;
            } else {
                $paramStr .= '|'.$this->checkString_e($value);
            }
        }

        return $paramStr;
    }

    public function getArray2StrForVerify($arrayList): string
    {
        $paramStr = '';
        $flag = 1;
        foreach ($arrayList as $key => $value) {
            if ($flag) {
                $paramStr .= $this->checkString_e($value);
                $flag = 0;
            } else {
                $paramStr .= '|'.$this->checkString_e($value);
            }
        }

        return $paramStr;
    }

    public function redirect2PG($paramList, $key)
    {
        $hashString = $this->getchecksumFromArray($paramList);
        $checksum = $this->encrypt_e($hashString, $key);
    }

    public function removeCheckSumParam($arrayList)
    {
        if (isset($arrayList['CHECKSUMHASH'])) {
            unset($arrayList['CHECKSUMHASH']);
        }

        return $arrayList;
    }

    public function getTxnStatus($requestParamList)
    {
        return $this->callAPI('PAYTM_STATUS_QUERY_URL', $requestParamList);
    }

    public function getTxnStatusNew($requestParamList)
    {
        return $this->callNewAPI('PAYTM_STATUS_QUERY_NEW_URL', $requestParamList);
    }

    public function initiateTxnRefund($requestParamList)
    {
        $CHECKSUM = $this->getRefundChecksumFromArray($requestParamList, 'PAYTM_MERCHANT_KEY', 0);
        $requestParamList['CHECKSUM'] = $CHECKSUM;

        return $this->callAPI('PAYTM_REFUND_URL', $requestParamList);
    }

    public function callAPI($apiURL, $requestParamList)
    {
        $jsonResponse = '';
        $responseParamList = [];
        $JsonData = json_encode($requestParamList);
        $postData = 'JsonData='.urlencode($JsonData);
        $ch = curl_init($apiURL);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SECONDS);
        curl_setopt($ch, CURLOPT_TIMEOUT, self::REQUEST_TIMEOUT_SECONDS);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Content-Length: '.strlen($postData)]
        );
        $jsonResponse = curl_exec($ch);
        $responseParamList = json_decode($jsonResponse, true);

        return $responseParamList;
    }

    public function callNewAPI($apiURL, $requestParamList)
    {
        $jsonResponse = '';
        $responseParamList = [];
        $JsonData = json_encode($requestParamList);
        $postData = 'JsonData='.urlencode($JsonData);
        $ch = curl_init($apiURL);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SECONDS);
        curl_setopt($ch, CURLOPT_TIMEOUT, self::REQUEST_TIMEOUT_SECONDS);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Content-Length: '.strlen($postData)]
        );
        $jsonResponse = curl_exec($ch);
        $responseParamList = json_decode($jsonResponse, true);

        return $responseParamList;
    }

    public function getRefundChecksumFromArray($arrayList, $key, $sort = 1)
    {
        if ($sort != 0) {
            ksort($arrayList);
        }
        $str = $this->getRefundArray2Str($arrayList);
        $salt = $this->generateSalt_e(4);
        $finalString = $str.'|'.$salt;
        $hash = hash('sha256', $finalString);
        $hashString = $hash.$salt;
        $checksum = $this->encrypt_e($hashString, $key);

        return $checksum;
    }

    public function getRefundArray2Str($arrayList)
    {
        $findmepipe = '|';
        $paramStr = '';
        $flag = 1;
        foreach ($arrayList as $key => $value) {
            $pospipe = strpos($value, $findmepipe);
            if ($pospipe !== false) {
                continue;
            }

            if ($flag) {
                $paramStr .= $this->checkString_e($value);
                $flag = 0;
            } else {
                $paramStr .= '|'.$this->checkString_e($value);
            }
        }

        return $paramStr;
    }

    public function callRefundAPI($refundApiURL, $requestParamList)
    {
        $jsonResponse = '';
        $responseParamList = [];
        $JsonData = json_encode($requestParamList);
        $postData = 'JsonData='.urlencode($JsonData);
        $ch = curl_init($refundApiURL);
        curl_setopt($ch, CURLOPT_URL, $refundApiURL);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SECONDS);
        curl_setopt($ch, CURLOPT_TIMEOUT, self::REQUEST_TIMEOUT_SECONDS);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $headers = [];
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        $jsonResponse = curl_exec($ch);
        $responseParamList = json_decode($jsonResponse, true);

        return $responseParamList;
    }

    public function payment(Request $request): View|Factory|JsonResponse|Application
    {
        $validator = Validator::make($request->all(), [
            'payment_id' => 'required|uuid',
        ]);

        if ($validator->fails()) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_400, null, $this->error_processor($validator)), 400);
        }

        $data = $this->paymentRequestService->find(id: $request['payment_id']);
        if (! isset($data) || (int) $data['is_paid'] !== 0) {
            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }
        $payer = json_decode($data['payer_information']);

        $paramList = [];
        $ORDER_ID = ! empty($data->gateway_reference) ? (string) $data->gateway_reference : Str::random(32);
        if (! $this->paymentRequestService->recordGatewayReference(id: $data->id, reference: $ORDER_ID)) {
            $this->logVerificationFailure(reason: 'reference_not_recorded', paymentRequestId: $data->id);

            return response()->json($this->response_formatter(GATEWAYS_DEFAULT_204), 200);
        }
        $CUST_ID = $data['payer_id'];
        $INDUSTRY_TYPE_ID = $request['INDUSTRY_TYPE_ID'];
        $CHANNEL_ID = $request['CHANNEL_ID'];
        $TXN_AMOUNT = round($data->payment_amount, 2);

        $paramList['MID'] = Config::get('paytm_config.PAYTM_MERCHANT_MID');
        $paramList['ORDER_ID'] = $ORDER_ID;
        $paramList['CUST_ID'] = $data['payer_id'];
        $paramList['INDUSTRY_TYPE_ID'] = $INDUSTRY_TYPE_ID;
        $paramList['CHANNEL_ID'] = $CHANNEL_ID;
        $paramList['TXN_AMOUNT'] = $TXN_AMOUNT;
        $paramList['WEBSITE'] = Config::get('paytm_config.PAYTM_MERCHANT_WEBSITE');

        $paramList['CALLBACK_URL'] = route('paytm.response', ['payment_id' => $data->id]);
        $paramList['MSISDN'] = $payer->phone;
        $paramList['EMAIL'] = $payer->email;
        $paramList['VERIFIED_BY'] = 'EMAIL';
        $paramList['IS_USER_VERIFIED'] = 'YES';

        $checkSum = $this->getChecksumFromArray($paramList, Config::get('paytm_config.PAYTM_MERCHANT_KEY'));

        return view('payment.paytm', compact('checkSum', 'paramList'));
    }

    public function callback(Request $request): JsonResponse|Redirector|RedirectResponse|Application
    {
        $paramList = $request->post();
        $paytmChecksum = (string) ($paramList['CHECKSUMHASH'] ?? '');

        $paymentRequest = null;
        $failureReason = 'checksum_mismatch';

        if ($paytmChecksum !== '' && $this->verifychecksum_e($paramList, Config::get('paytm_config.PAYTM_MERCHANT_KEY'), $paytmChecksum) == 'TRUE') {
            $orderId = (string) ($paramList['ORDERID'] ?? '');
            $paymentRequest = $orderId === '' ? null : $this->paymentRequestService->findByGatewayReference(paymentMethod: self::PAYMENT_METHOD, reference: $orderId);
            $failureReason = $this->getVerificationFailureReason(paramList: $paramList, paymentRequest: $paymentRequest);

            if ($failureReason === null) {
                $data = $this->claimPaymentAndRunSuccessHook(
                    paymentRequestId: (string) $paymentRequest->id,
                    transactionId: (string) $paramList['TXNID'],
                );

                return $this->payment_response($data, 'success');
            }
        }

        $this->logVerificationFailure(reason: $failureReason, paymentRequestId: $paymentRequest?->id);

        if (isset($paymentRequest) && (int) $paymentRequest->is_paid === 0 && function_exists($paymentRequest->failure_hook)) {
            call_user_func($paymentRequest->failure_hook, $paymentRequest);
        }

        $payment_data = $paymentRequest ?? $this->paymentRequestService->find(id: $request['payment_id']);

        return $this->payment_response($payment_data, 'fail');
    }

    private function getVerificationFailureReason(array $paramList, ?PaymentRequest $paymentRequest): ?string
    {
        $currency = (string) ($paramList['CURRENCY'] ?? $paymentRequest?->currency_code ?? '');

        if (($paramList['STATUS'] ?? null) !== 'TXN_SUCCESS') {
            return 'transaction_not_successful';
        }

        if ($paymentRequest === null) {
            return 'unknown_reference';
        }

        try {
            $amountMinorUnits = $this->paymentRequestService->getMinorUnitsFromAmount(amount: (string) ($paramList['TXNAMOUNT'] ?? ''), currency: $currency);
        } catch (InvalidArgumentException) {
            return 'amount_invalid';
        }

        return match (true) {
            ! hash_equals((string) Config::get('paytm_config.PAYTM_MERCHANT_MID'), (string) ($paramList['MID'] ?? '')) => 'merchant_mismatch',
            ! $this->paymentRequestService->isAmountMatched(paymentRequest: $paymentRequest, amountMinorUnits: $amountMinorUnits, currency: $currency) => 'amount_mismatch',
            default => null,
        };
    }

    private function logVerificationFailure(string $reason, ?string $paymentRequestId): void
    {
        Log::warning('payment_verification_failed', ['gateway' => self::PAYMENT_METHOD, 'reason' => $reason, 'payment_request_id' => $paymentRequestId]);
    }

    private function claimPaymentAndRunSuccessHook(string $paymentRequestId, ?string $transactionId): ?Model
    {
        return DB::transaction(function () use ($paymentRequestId, $transactionId): ?Model {
            $isClaimed = $this->paymentRequestService->claimAsPaid(id: $paymentRequestId, attributes: [
                'payment_method' => self::PAYMENT_METHOD,
                'transaction_id' => $transactionId,
            ]);

            $paymentRequest = $this->paymentRequestService->find(id: $paymentRequestId);
            if ($isClaimed && isset($paymentRequest)) {
                $this->paymentRequestService->applySuccessHook(paymentRequest: $paymentRequest);
            }

            return $paymentRequest;
        });
    }
}

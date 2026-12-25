<?php

namespace App\Traits;

use App\Models\Order;
use App\Models\Setting;
use App\Rules\AllowedRedirectLink;
use App\Services\New\PaymentRequestService;
use Carbon\Carbon;
use Exception;
use Illuminate\Foundation\Application;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Routing\Redirector;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

trait Processor
{
    private const PAYMENT_RESULT_FLAGS = ['success', 'fail'];

    public function response_formatter($constant, $content = null, $errors = []): array
    {
        $constant = (array) $constant;
        $constant['content'] = $content;
        $constant['errors'] = $errors;

        return $constant;
    }

    public function error_processor($validator): array
    {
        $errors = [];
        foreach ($validator->errors()->getMessages() as $index => $error) {
            $errors[] = ['error_code' => $index, 'message' => self::translate($error[0])];
        }

        return $errors;
    }

    public function translate($key)
    {
        try {
            App::setLocale('en');
            $lang_array = include base_path('resources/lang/'.'en'.'/lang.php');
            $processed_key = ucfirst(str_replace('_', ' ', str_ireplace(['\'', '"', ',', ';', '<', '>', '?'], ' ', $key)));
            if (! array_key_exists($key, $lang_array)) {
                $lang_array[$key] = $processed_key;
                $str = '<?php return '.var_export($lang_array, true).';';
                file_put_contents(base_path('resources/lang/'.'en'.'/lang.php'), $str);
                $result = $processed_key;
            } else {
                $result = __('lang.'.$key);
            }

            return $result;
        } catch (Exception $exception) {
            return $key;
        }
    }

    public function payment_config($key, $settings_type): ?object
    {
        try {
            $config = DB::table('addon_settings')->where('key_name', $key)
                ->where('settings_type', $settings_type)->first();
        } catch (Exception $exception) {
            return new Setting;
        }

        return (isset($config)) ? $config : null;
    }

    public function file_uploader(string $dir, string $format, $image = null, $old_image = null)
    {
        if ($image == null) {
            return $old_image ?? 'def.png';
        }

        if (isset($old_image)) {
            Storage::disk('public')->delete($dir.$old_image);
        }

        $imageName = Carbon::now()->toDateString().'-'.uniqid().'.'.$format;
        if (! Storage::disk('public')->exists($dir)) {
            Storage::disk('public')->makeDirectory($dir);
        }
        Storage::disk('public')->put($dir.$imageName, file_get_contents($image));

        return $imageName;
    }

    public function payment_response($payment_info, $payment_flag): Application|JsonResponse|Redirector|RedirectResponse|\Illuminate\Contracts\Foundation\Application
    {
        if ($payment_info === null) {
            return redirect()->route('payment-fail');
        }

        $payment_flag = in_array($payment_flag, self::PAYMENT_RESULT_FLAGS, true) ? $payment_flag : 'fail';

        $getNewUser = 0;
        $additionalData = json_decode($payment_info->additional_data, true);

        if (isset($additionalData['new_customer_id']) && isset($additionalData['is_guest_in_order'])) {
            $getNewUser = ($additionalData['new_customer_id'] != 0) ? 1 : 0;
        }

        $orderIds = blank($payment_info['transaction_id']) ? [] : Order::where(['transaction_ref' => $payment_info['transaction_id']])->pluck('id')->toArray();
        $encodedOrderIds = base64_encode(json_encode($orderIds));

        $token_string = 'payment_method='.$payment_info->payment_method.'&&transaction_reference='.$payment_info->transaction_id;
        $isAwaitingReview = $payment_flag === 'success' && app(PaymentRequestService::class)->isAwaitingReview(id: $payment_info->id);
        $reviewQuery = $isAwaitingReview ? '&&review=1' : '';
        if (in_array($payment_info->payment_platform, ['web', 'app']) && $payment_info['external_redirect_link'] != null && AllowedRedirectLink::isAllowed(link: $payment_info['external_redirect_link'])) {
            return redirect($payment_info['external_redirect_link'].'?flag='.$payment_flag.'&&token='.base64_encode($token_string).'&&new_user='.$getNewUser.'&&order_ids='.$encodedOrderIds.$reviewQuery);
        }

        return redirect()->route('payment-'.$payment_flag, ['token' => base64_encode($token_string), 'new_user' => $getNewUser, 'order_ids' => $encodedOrderIds] + ($isAwaitingReview ? ['review' => 1] : []));
    }
}

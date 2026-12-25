<?php

namespace App\Traits;

use App\Models\DeliverymanNotification;
use App\Models\OrderExpectedDeliveryHistory;
use App\Models\OrderStatusHistory;
use App\Services\New\DeliveryRestriction\CountryCodeService;
use App\Services\New\DeliveryRestriction\ZipCodeService;

trait CommonTrait
{
    use PreciseNumber;

    public static function add_expected_delivery_date_history($order_id, $user_id, $value, $user_type, $cause = null): void
    {
        if ($order_id && $user_id && $value && $user_type) {
            $delivery_history = new OrderExpectedDeliveryHistory;
            $delivery_history->order_id = $order_id;
            $delivery_history->user_id = $user_id;
            $delivery_history->user_type = $user_type;
            $delivery_history->expected_delivery_date = $value;
            $delivery_history->cause = $cause;
            $delivery_history->save();
        }
    }

    public static function add_order_status_history($order_id, $user_id, $status, $user_type, $cause = null): void
    {
        if ($order_id && ($user_id || $user_id == '0') && $status && $user_type) {
            $delivery_history = new OrderStatusHistory;
            $delivery_history->order_id = $order_id;
            $delivery_history->user_id = $user_id;
            $delivery_history->user_type = $user_type;
            $delivery_history->status = $status;
            $delivery_history->cause = $cause;
            $delivery_history->save();
        }
    }

    public static function add_deliveryman_push_notification($data, $delivery_man_id): void
    {
        if ($data && $delivery_man_id) {
            $notification = new DeliverymanNotification;
            $notification->order_id = $data['order_id'];
            $notification->delivery_man_id = $delivery_man_id;
            $notification->description = $data['description'];
            $notification->save();
        }
    }

    public function get_delivery_country_array(): array
    {
        $data = [];
        foreach (app(CountryCodeService::class)->getCachedAllowedCountries()->pluck('code') as $countryCode) {
            foreach (COUNTRIES as $key => $country) {
                if ($country['code'] == $countryCode) {
                    $data[$key]['code'] = $country['code'];
                    $data[$key]['name'] = $country['name'];
                }
            }

        }

        return $data;
    }

    public function delivery_country_exist_check($input_country): bool
    {
        $data = [];
        foreach (app(CountryCodeService::class)->getCachedAllowedCountries()->pluck('code') as $code) {
            foreach (COUNTRIES as $country) {
                $country['code'] == $code ? $data[] = $country['name'] : '';
            }
        }

        return in_array($input_country, $data);
    }

    public function delivery_zipcode_exist_check($input_zip): bool
    {
        return in_array($input_zip, app(ZipCodeService::class)->getCachedAllowedZipCodes());
    }
}

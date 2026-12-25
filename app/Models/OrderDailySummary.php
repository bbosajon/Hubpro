<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderDailySummary extends Model
{
    protected $fillable = [
        'summary_date',
        'business_module',
        'seller_is',
        'seller_id',
        'order_status',
        'payment_status',
        'order_count',
        'order_amount',
        'refund_amount',
        'tax_amount',
        'shipping_amount',
        'discount_amount',
        'coupon_order_count',
        'coupon_discount_amount',
        'customer_order_count',
        'item_line_count',
        'item_order_count',
        'item_quantity',
        'item_amount',
        'refunded_item_amount',
        'item_discount_order_count',
        'item_discount_amount',
        'campaign_item_amount',
        'admin_in_house_earning',
        'admin_commission_earning',
        'admin_shipping_earning',
        'admin_discount_given',
        'vendor_order_earning',
        'vendor_shipping_earning',
        'vendor_discount_given',
        'vendor_sellerwise_shipping_earning',
        'vendor_deliveryman_incentive',
        'vendor_borne_discount',
        'vendor_last_order_at',
    ];

    protected $casts = [
        'summary_date' => 'date',
        'seller_id' => 'integer',
        'order_count' => 'integer',
        'order_amount' => 'float',
    ];
}

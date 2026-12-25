<?php

namespace App\Utils;

use App\Enums\BusinessModule;
use App\Events\OrderEditDuePaymentEvent;
use App\Models\BusinessSetting;
use App\Models\Cart;
use App\Models\CartShipping;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderDetailsRewards;
use App\Models\OrderStatusHistory;
use App\Models\ReferralCustomer;
use App\Models\Seller;
use App\Models\ShippingType;
use App\Services\New\BusinessSettingService;
use App\Traits\CommonTrait;
use App\Traits\PdfGenerator;
use Carbon\Carbon;
use Modules\TaxModule\app\Models\OrderTax;
use Modules\TaxModule\app\Traits\VatTaxManagement;

class OrderManager
{
    use CommonTrait, PdfGenerator;
    use VatTaxManagement;

    public static function getOrderAddressId(?string $type = 'shipping_address', ?int $id = null): ?int
    {
        $addressId = 0;
        if ($type == 'shipping_address') {
            $addressId = session('address_id') ? session('address_id') : 0;
            if (! is_null($id) && ! session()->has('address_id')) {
                $addressId = $id;
            }
        }

        if ($type == 'billing_address') {
            $addressId = session('billing_address_id') ? session('billing_address_id') : 0;
            if (! is_null($id) && ! session()->has('billing_address_id')) {
                $addressId = $id;
            }
            $addressId = getWebConfig('billing_input_by_customer') ? $addressId : null;
        }

        return $addressId;
    }

    public static function getTotalCouponAmount($request, $couponCode): array
    {
        $user = Helpers::getCustomerInformation($request);
        if ($user == 'offline') {
            return [
                'status' => false,
                'messages' => translate('Coupon not applicable'),
            ];
        }
        $couponLimit = Order::where(['customer_id' => $user['id'], 'coupon_code' => $couponCode])
            ->groupBy('order_group_id')->get()->count();

        $firstCoupon = Coupon::where(['code' => $couponCode])
            ->where('status', 1)
            ->businessModule(BusinessModule::RETAIL)
            ->whereDate('start_date', '<=', date('Y-m-d'))
            ->whereDate('expire_date', '>=', date('Y-m-d'))->first();

        if (! $firstCoupon) {
            return [
                'status' => false,
                'messages' => translate('Invalid coupon'),
            ];
        }

        $coupon = null;
        if ($firstCoupon['coupon_type'] == 'first_order') {
            $coupon = $firstCoupon;
        } elseif ($firstCoupon['limit'] > $couponLimit) {
            $coupon = $firstCoupon;
        } else {
            return [
                'status' => false,
                'messages' => translate('Sorry this coupon is not valid for this user').'!',
            ];
        }

        if ($coupon && $coupon['coupon_type'] == 'first_order') {
            if (Order::where(['customer_id' => $user['id']])->count() > 0) {
                return [
                    'status' => false,
                    'messages' => translate('Sorry this coupon is not valid for this user').'!',
                ];
            }
        }

        $cartList = CartManager::getCartListQueryAPI(request: $request, type: 'checked');
        if (count($cartList) <= 0) {
            return [
                'status' => false,
                'messages' => translate('Please add item to cart'),
            ];
        }

        $couponType = $coupon?->coupon_type ?? null;
        $couponDiscountType = $coupon?->discount_type ?? null;
        $couponDiscount = $coupon?->discount ?? 0;

        if ($coupon['customer_id'] != 0 && $coupon['customer_id'] != $user['id']) {
            return [
                'status' => false,
                'messages' => translate('Coupon not valid'),
            ];
        }

        $onlyProductTotalAmount = 0;
        if ($coupon->coupon_type == 'first_order') {
            foreach ($cartList as $cartItem) {
                $onlyProductTotalAmount += ($cartItem['price'] - $cartItem['discount']) * $cartItem['quantity'];
            }
        }

        $couponVendorsApplicable = false;
        if ($coupon->coupon_type != 'first_order') {
            foreach ($cartList as $cartItem) {
                if (($coupon->seller_id == '0') || (is_null($coupon->seller_id) && $cartItem['seller_is'] == 'admin') || ($coupon->seller_id == $cartItem['seller_id'] && $cartItem['seller_is'] == 'seller')) {
                    $couponVendorsApplicable = true;
                }
            }
            if (! $couponVendorsApplicable) {
                return [
                    'status' => false,
                    'messages' => translate('Coupon not applicable to selected vendors'),
                ];
            }
        }

        if ($coupon->coupon_type == 'discount_on_purchase') {
            foreach ($cartList as $cartItem) {
                if (($coupon->seller_id == '0') || (is_null($coupon->seller_id) && $cartItem['seller_is'] == 'admin') || ($coupon->seller_id == $cartItem['seller_id'] && $cartItem['seller_is'] == 'seller')) {
                    $onlyProductTotalAmount += ($cartItem['price'] - $cartItem['discount']) * $cartItem['quantity'];
                }
            }
        }

        $discount = 0;
        if ($coupon->coupon_type == 'first_order' || $coupon->coupon_type == 'discount_on_purchase') {
            if ($onlyProductTotalAmount <= 0 || $couponDiscount > $onlyProductTotalAmount || $coupon['min_purchase'] > $onlyProductTotalAmount) {
                return [
                    'status' => false,
                    'messages' => translate('Minimum purchase amount not reached for this coupon.'),
                ];
            }

            if ($couponDiscountType == 'percentage') {
                $discountAmount = ($onlyProductTotalAmount * $couponDiscount) / 100;
                $discount = $discountAmount > $coupon['max_discount'] ? $coupon['max_discount'] : $discountAmount;
            } else {
                $discount = $couponDiscount;
            }
        } elseif ($coupon->coupon_type == 'free_delivery') {
            foreach ($cartList as $cartItem) {
                if (($coupon->seller_id == '0') || (is_null($coupon->seller_id) && $cartItem['seller_is'] == 'admin') || ($coupon->seller_id == $cartItem['seller_id'] && $cartItem['seller_is'] == 'seller')) {
                    $onlyProductTotalAmount += ($cartItem['price'] - $cartItem['discount']) * $cartItem['quantity'];
                }
            }

            foreach ($cartList->groupBy('cart_group_id') as $cartGroupItem) {
                $cartItem = $cartGroupItem->first();
                if ($cartItem) {
                    if (($coupon->seller_id == '0') || (is_null($coupon->seller_id) && $cartItem['seller_is'] == 'admin') || ($coupon->seller_id == $cartItem['seller_id'] && $cartItem['seller_is'] == 'seller')) {
                        $discount += CartManager::get_shipping_cost(groupId: $cartItem['cart_group_id'], type: 'checked');
                    }
                }
            }

            if ($discount <= 0) {
                return [
                    'status' => false,
                    'messages' => translate('Not applicable for current shipping cost'),
                ];
            }
        }

        if ($discount > 0) {
            session()->put('coupon_code', $coupon['code']);
            session()->put('coupon_type', $couponType);
            session()->put('coupon_discount', $discount);
            session()->put('coupon_bearer', $coupon->coupon_bearer);
            session()->put('coupon_seller_id', $coupon->seller_id);

            return [
                'status' => true,
                'discount' => $discount,
                'coupon_type' => $couponType,
                'total_cart_amount' => $onlyProductTotalAmount,
                'messages' => translate('Coupon applied successfully').'!',
            ];
        }

        return [
            'status' => false,
            'messages' => translate('Coupon not valid'),
        ];
    }

    public static function getGroupWiseCouponArray($request, $couponCode, $applicableAmount, $discountAmount, $groupId, $cartListGroup): array
    {
        $user = Helpers::getCustomerInformation($request);
        if ($applicableAmount <= 0 || $discountAmount <= 0 || $user == 'offline') {
            return [
                'discount' => 0,
                'coupon_bearer' => 'inhouse',
                'coupon_code' => 0,
                'coupon_type' => null,
            ];
        }

        $couponLimit = Order::where(['customer_id' => $user['id'], 'coupon_code' => $couponCode])
            ->groupBy('order_group_id')->get()->count();

        $firstCoupon = Coupon::where(['code' => $couponCode])
            ->where('status', 1)
            ->businessModule(BusinessModule::RETAIL)
            ->whereDate('start_date', '<=', date('Y-m-d'))
            ->whereDate('expire_date', '>=', date('Y-m-d'))->first();

        $coupon = $firstCoupon && $firstCoupon['coupon_type'] == 'first_order' ? $firstCoupon : (($firstCoupon && $firstCoupon['limit'] > $couponLimit) ? $firstCoupon : null);

        if (! $coupon) {
            return [
                'discount' => 0,
                'coupon_bearer' => 'inhouse',
                'coupon_code' => 0,
                'coupon_type' => null,
            ];
        }

        $firstOrderCoupon = $coupon->coupon_type == 'first_order';
        $discountOnPurchaseCoupon = $coupon->coupon_type == 'discount_on_purchase';
        $freeDeliveryCoupon = $coupon->coupon_type == 'free_delivery';

        $onlyProductTotalAmount = 0;
        if ($firstOrderCoupon) {
            foreach ($cartListGroup as $cartListGroupKey => $cartList) {
                if ($cartListGroupKey == $groupId) {
                    foreach ($cartList as $cartItem) {
                        $onlyProductTotalAmount += ($cartItem['price'] - $cartItem['discount']) * $cartItem['quantity'];
                    }
                }
            }
        }

        if ($discountOnPurchaseCoupon) {
            foreach ($cartListGroup as $cartListGroupKey => $cartList) {
                if ($cartListGroupKey == $groupId) {
                    foreach ($cartList as $cartItem) {
                        if (($coupon->seller_id == '0') || (is_null($coupon->seller_id) && $cartItem['seller_is'] == 'admin') || ($coupon->seller_id == $cartItem['seller_id'] && $cartItem['seller_is'] == 'seller')) {
                            $onlyProductTotalAmount += ($cartItem['price'] - $cartItem['discount']) * $cartItem['quantity'];
                        }
                    }
                }
            }
        }

        $discount = 0;
        if ($firstOrderCoupon || $discountOnPurchaseCoupon) {
            $discount = ($onlyProductTotalAmount * $discountAmount) / $applicableAmount;
        } elseif ($freeDeliveryCoupon) {
            foreach ($cartListGroup as $cartListGroupKey => $cartList) {
                if ($cartListGroupKey == $groupId) {
                    $cartItem = $cartList->first();
                    if ($cartItem) {
                        if (($coupon->seller_id == '0') || (is_null($coupon->seller_id) && $cartItem['seller_is'] == 'admin') || ($coupon->seller_id == $cartItem['seller_id'] && $cartItem['seller_is'] == 'seller')) {
                            $discount += CartManager::get_shipping_cost(groupId: $groupId, type: 'checked');
                        }
                    }
                }
            }
        }

        $couponBearer = $coupon->coupon_bearer;

        return [
            'discount' => $discount,
            'coupon_bearer' => $couponBearer,
            'coupon_code' => $coupon->code,
            'coupon_type' => $coupon->coupon_type,
        ];
    }

    public static function checkCustomerReferralDiscount(object|array|null $request = null)
    {
        $user = Helpers::getCustomerInformation($request);
        if ($user != 'offline') {
            $referralCustomer = ReferralCustomer::where('user_id', $user['id'])->where('is_used', 0)->first();
            $isFirstOrder = Order::where(['customer_id' => $user['id'], 'order_status' => 'delivered', 'payment_status' => 'paid', 'order_type' => 'default_type'])->count();

            return $referralCustomer && $isFirstOrder <= 0 ? $referralCustomer : null;
        }

        return null;
    }

    public static function redeemReferralDiscount($referralCustomer, $totalAmount, $groupAmount): float|int
    {
        if ($referralCustomer) {
            $discountAmount = $referralCustomer->customer_discount_amount;
            $validity = $referralCustomer->customer_discount_validity;
            $type = $referralCustomer->customer_discount_validity_type;

            $expirationDate = Carbon::parse($referralCustomer->created_at);
            if ($type == 'day') {
                $expirationDate->addDays($validity);
            } elseif ($type == 'week') {
                $expirationDate->addWeeks($validity);
            } elseif ($type == 'month') {
                $expirationDate->addMonths($validity);
            } else {
                return 0;
            }

            if (Carbon::now()->greaterThan($expirationDate)) {
                return 0;
            }

            if ($referralCustomer->customer_discount_amount_type === 'percentage') {
                return ($groupAmount * $discountAmount) / 100;
            }

            return ($discountAmount * $groupAmount) / $totalAmount;
        }

        return 0;
    }

    public static function getVendorWiseCartList(array|object|null $data = []): array
    {
        $cartListQuery = CartManager::getCartListQuery(type: 'checked');
        $cartListQueryGroup = $cartListQuery?->groupBy('cart_group_id');
        $checkReferralDiscount = OrderManager::checkCustomerReferralDiscount(request: ($data['requestObj'] ?? request()->all()));
        $onlyProductPriceGrandTotal = CartManager::getOnlyCartProductPriceGrandTotal(type: 'checked');

        $shippingModel = getWebConfig(name: 'shipping_method');
        $adminShipping = ShippingType::where('seller_id', 0)->first();

        $couponCode = $data['coupon_code'] ?? session('coupon_code');
        $totalCouponDiscountInfo = OrderManager::getTotalCouponAmount(request: ($data['requestObj'] ?? request()->all()), couponCode: $couponCode);
        $totalCouponDiscount = $totalCouponDiscountInfo['discount'] ?? 0;

        $vendorWiseCartList = [];
        foreach ($cartListQueryGroup as $groupId => $cartListQueryGroupItem) {

            $couponInfo = OrderManager::getGroupWiseCouponArray(
                request: ($data['requestObj'] ?? request()->all()),
                couponCode: $couponCode,
                applicableAmount: $totalCouponDiscountInfo['total_cart_amount'] ?? 0,
                discountAmount: $totalCouponDiscountInfo['discount'] ?? 0,
                groupId: $groupId,
                cartListGroup: $cartListQueryGroup
            );
            $shippingCost = CartManager::get_shipping_cost(groupId: $groupId, type: 'checked');
            $freeDelivery = OrderManager::getFreeDeliveryOrderAmountArray($groupId);
            $isShippingFree = 0;
            $freeShippingDiscount = 0;
            $freeDeliveryBearer = null;
            $extraDiscountType = null;
            if ($freeDelivery['status'] && $freeDelivery['shipping_cost_saved'] > 0 && $couponInfo['coupon_type'] != 'free_delivery') {
                $isShippingFree = 1;
                $extraDiscountType = 'free_shipping_over_order_amount';
                $freeShippingDiscount = $shippingCost;
                $freeDeliveryBearer = $freeDelivery['responsibility'];
            }

            $firstCartItem = $cartListQueryGroupItem->first();
            $cartGroupGrandTotal = CartManager::cart_grand_total(cartGroupId: $groupId, type: 'checked');
            $onlyGroupPriceGrandTotal = CartManager::getOnlyCartProductPriceGrandTotal(cartGroupId: $groupId, type: 'checked');

            if ($shippingModel == 'inhouse_shipping' || $firstCartItem['seller_is'] == 'admin') {
                $shippingType = $adminShipping;
            } elseif ($firstCartItem['seller_is'] != 'admin') {
                $shippingType = ShippingType::where(['seller_id' => $firstCartItem['seller_id']])->first();
            }

            $shippingMethod = CartShipping::where(['cart_group_id' => $groupId])->first();
            $shippingMethodId = isset($shippingMethod) ? $shippingMethod->shipping_method_id : 0;
            $cartGroupOrderAmount = $cartGroupGrandTotal - ($couponInfo['discount'] ?? 0) - $freeShippingDiscount;

            $referAndEarnDiscount = OrderManager::redeemReferralDiscount(
                referralCustomer: $checkReferralDiscount,
                totalAmount: $onlyProductPriceGrandTotal - $totalCouponDiscount,
                groupAmount: $onlyGroupPriceGrandTotal - ($couponInfo['discount'] ?? 0),
            );

            $vendorWiseCartList[$groupId] = [
                'seller_id' => $firstCartItem['seller_id'],
                'seller_is' => $firstCartItem['seller_is'],
                'grand_total' => $cartGroupGrandTotal,
                'order_amount' => $cartGroupOrderAmount,
                'coupon_code' => $couponInfo['coupon_code'] ?? 0,
                'coupon_bearer' => $couponInfo['coupon_bearer'] ?? 'inhouse',
                'coupon_type' => $couponInfo['coupon_type'] ?? null,
                'coupon_discount' => $couponInfo['discount'] ?? 0,
                'discount_type' => $couponInfo['discount'] == 0 ? null : 'coupon_discount',
                'shipping_cost' => $shippingCost,
                'shipping_address_id' => OrderManager::getOrderAddressId(type: 'shipping_address', id: $data['address_id'] ?? null),
                'billing_address_id' => OrderManager::getOrderAddressId(type: 'billing_address', id: $data['billing_address_id'] ?? null),
                'shipping_type' => isset($shippingType?->shipping_type) ? $shippingType->shipping_type : 'order_wise',
                'is_shipping_free' => $isShippingFree,
                'shipping_method_id' => $shippingMethodId,
                'free_delivery_discount' => $freeShippingDiscount ?? 0,
                'extra_discount_type' => $extraDiscountType,
                'free_delivery_bearer' => $firstCartItem['seller_is'] == 'seller' ? $freeDeliveryBearer : 'admin',
                'refer_and_earn_discount' => $referAndEarnDiscount,
                'cart_list' => $cartListQueryGroupItem,
                'cart_group_id' => $groupId,
            ];
        }

        return $vendorWiseCartList;
    }

    public static function processOrderGenerateData(array|object|null $data = []): array
    {
        $taxConfig = self::getTaxSystemType();
        $cartItemsArray = [];

        $vendorWiseCartList = OrderManager::getVendorWiseCartList(data: [
            'coupon_code' => $data['coupon_code'] ?? (session('coupon_code') ?? ''),
            'address_id' => $data['address_id'] ?? session('address_id'),
            'billing_address_id' => $data['billing_address_id'] ?? session('billing_address_id'),
            'requestObj' => $data['requestObj'] ?? null,
        ]);

        $modifiedVendorWiseCartList = [];
        foreach ($vendorWiseCartList as $vendorWiseGroupId => $vendorWiseCart) {

            if ($vendorWiseCart['is_shipping_free'] == 1) {
                $totalDiscountOnProduct = $vendorWiseCart['coupon_discount'] + $vendorWiseCart['refer_and_earn_discount'];
            } elseif ($vendorWiseCart['coupon_type'] == 'free_delivery') {
                $totalDiscountOnProduct = $vendorWiseCart['refer_and_earn_discount'];
            } else {
                $totalDiscountOnProduct = $vendorWiseCart['coupon_discount'] + $vendorWiseCart['free_delivery_discount'] + $vendorWiseCart['refer_and_earn_discount'];
            }

            $totalDiscountProductPrice = 0;
            $totalApplicableShippingAmount = 0;
            foreach ($vendorWiseCart['cart_list'] as $cartItem) {
                if ($cartItem->product) {
                    $currentProductDiscountedPrice = ($cartItem->price - $cartItem->discount) * $cartItem->quantity;
                    $totalDiscountProductPrice += $currentProductDiscountedPrice;
                    $totalApplicableShippingAmount += $cartItem?->product?->product_type == 'digital' ? 0 : $currentProductDiscountedPrice;
                }
            }

            $vendorWiseCartAppliedTax = 0;
            $vendorWiseCart['applied_tax_cart_list'] = [];
            foreach ($vendorWiseCart['cart_list'] as $cartItem) {
                if ($cartItem->product) {
                    $totalDiscountPrice = ($cartItem->price - $cartItem->discount) * $cartItem->quantity;
                    $appliedDiscountAmount = $totalDiscountOnProduct > 0 ? ($totalDiscountOnProduct * $totalDiscountPrice) / $totalDiscountProductPrice : 0;
                    $appliedTaxAmount = CartManager::getAppliedTaxAmount(
                        product: $cartItem->product,
                        taxConfig: $taxConfig,
                        totalDiscountedPrice: $totalDiscountPrice,
                        appliedDiscountedAmount: $appliedDiscountAmount,
                    );

                    $appliedTaxIds = CartManager::getAppliedTaxIds(
                        product: $cartItem->product,
                        taxConfig: $taxConfig
                    );
                    $appliedShippingTaxIds = CartManager::getAppliedShippingTaxIds(
                        taxConfig: $taxConfig,
                    );
                    $taxableShippingCost = $vendorWiseCart['is_shipping_free'] == 1
                        ? $vendorWiseCart['shipping_cost'] - $vendorWiseCart['free_delivery_discount']
                        : ($vendorWiseCart['coupon_type'] == 'free_delivery' ? $vendorWiseCart['shipping_cost'] - $vendorWiseCart['coupon_discount'] : $vendorWiseCart['shipping_cost']);
                    $appliedShippingTaxAmount = CartManager::getAppliedShippingTaxAmount(
                        taxConfig: $taxConfig,
                        totalShippingCost: $taxableShippingCost,
                        totalDiscountedPrice: $totalDiscountPrice,
                        applicableShippingAmount: $totalApplicableShippingAmount,
                    );

                    $vendorWiseCartAppliedTax += $appliedTaxAmount;
                    $vendorWiseCartAppliedTax += $cartItem?->product?->product_type == 'digital' ? 0 : $appliedShippingTaxAmount;
                    $vendorWiseCart['applied_tax_cart_list'][] = [
                        'cart_id' => $cartItem->id,
                        'cart_group_id' => $cartItem->cart_group_id,
                        'product_id' => $cartItem->product->id,
                        'quantity' => $cartItem->quantity,
                        'price' => $cartItem->price,
                        'discount' => $cartItem->discount,
                        'seller_id' => $cartItem->seller_id,
                        'seller_is' => $cartItem->seller_is,
                        'discounted_price' => ($cartItem->price - $cartItem->discount),
                        'total_discounted_price' => $totalDiscountPrice,
                        'applied_discounted_amount' => $appliedDiscountAmount,
                        'applied_tax_amount' => $appliedTaxAmount,
                        'applied_shipping_cost_tax' => $cartItem?->product?->product_type == 'digital' ? 0 : $appliedShippingTaxAmount,
                        'applied_tax_ids' => $appliedTaxIds,
                        'applied_shipping_cost_tax_ids' => $cartItem?->product?->product_type == 'digital' ? [] : $appliedShippingTaxIds,
                    ];
                }
            }
            $vendorWiseCart['total_tax_amount'] = $vendorWiseCartAppliedTax;
            $vendorWiseCart['order_amount_with_tax'] = $vendorWiseCart['order_amount'] + $vendorWiseCartAppliedTax;
            $modifiedVendorWiseCartList[] = $vendorWiseCart;
        }

        return $modifiedVendorWiseCartList;
    }

    public static function addOrderDetailsRewardData($orderId, $productId, $orderDetailsId, $price, $totalPrice, $couponCode, $couponDiscount): void
    {
        $loyaltyPointKeys = self::getLoyaltyPointKeys();
        $businessSettings = BusinessSetting::whereIn('type', $loyaltyPointKeys)->pluck('value', 'type')->toArray();
        $loyaltyPointStatus = (int) ($businessSettings['loyalty_point_status'] ?? 0);
        $loyaltyPointForEachOrder = (int) ($businessSettings['loyalty_point_for_each_order'] ?? 0);

        if (! empty($couponCode)) {
            $coupon = Coupon::where('code', $couponCode)->where('status', 1)->first();
            if ($couponDiscount > 0) {
                $individualCouponDiscount = ((float) $couponDiscount * (float) $price) / $totalPrice;
                $coupon['individual_coupon_discount'] = $individualCouponDiscount;
            }
            $orderRewardDetails = self::getOrderRewardDetails(
                type: 'coupon',
                data: $coupon,
                orderId: $orderId,
                orderDetailsId: $orderDetailsId
            );
            if (! empty($orderRewardDetails)) {
                OrderDetailsRewards::updateOrCreate([
                    'order_id' => $orderId,
                    'order_details_id' => $orderDetailsId,
                    'reward_type' => 'coupon',
                ], $orderRewardDetails);
            }
        }
        if ($loyaltyPointStatus && $loyaltyPointForEachOrder) {
            if (isset($businessSettings['loyalty_point_item_purchase_point']) && $businessSettings['loyalty_point_item_purchase_point'] > 0) {
                $couponDiscountShare = (! empty($couponCode) && $couponDiscount > 0 && $totalPrice > 0)
                    ? ((float) $couponDiscount * (float) $price) / $totalPrice
                    : 0;
                $loyaltyPointBase = Convert::default((float) $price - $couponDiscountShare);
                $individualLoyaltyPoint = floor($loyaltyPointBase * $businessSettings['loyalty_point_item_purchase_point'] / 100);
                $businessSettings['individual_loyalty_point'] = $individualLoyaltyPoint;
                $orderRewardDetails = self::getOrderRewardDetails(
                    type: 'loyalty_point',
                    data: $businessSettings,
                    orderId: $orderId,
                    orderDetailsId: $orderDetailsId
                );
                if (! empty($orderRewardDetails)) {
                    OrderDetailsRewards::updateOrCreate([
                        'order_id' => $orderId,
                        'order_details_id' => $orderDetailsId,
                        'reward_type' => 'loyalty_point',
                    ], $orderRewardDetails);
                }
            }
        }
    }

    public static function getAddOrderTaxDetails($systemTaxVat, $taxRate, $orderId, $data = [], $taxOn = 'basic'): void
    {
        OrderTax::insert([
            'tax_name' => $taxRate['name'],
            'tax_type' => $systemTaxVat->tax_type,
            'tax_on' => $taxOn,
            'tax_rate' => $taxRate['tax_rate'],
            'tax_amount' => $data['tax_amount'] ?? 0,
            'before_tax_amount' => $data['before_tax_amount'] ?? 0,
            'after_tax_amount' => $data['after_tax_amount'] ?? 0,
            'tax_payer' => 'vendor',
            'order_id' => $orderId,
            'order_type' => 'order',
            'quantity' => $data['quantity'] ?? 0,
            'tax_id' => $taxRate['id'],
            'taxable_id' => '',
            'taxable_type' => '',
            'seller_id' => $data['seller_id'] ?? 0,
            'seller_type' => $data['seller_type'] ?? 'admin',
            'system_tax_setup_id' => $systemTaxVat->id,
            'tax_for' => 'tax_for_orders',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function getLoyaltyPointKeys(): array
    {
        return [
            'loyalty_point_status',
            'loyalty_point_exchange_rate',
            'loyalty_point_item_purchase_point',
            'loyalty_point_minimum_point',
            'loyalty_point_each_order_status',
            'loyalty_point_for_each_order',
        ];
    }

    public static function getOrderRewardDetails(string $type, mixed $data, int $orderId, int $orderDetailsId): array
    {
        if ($type === 'coupon' && $data instanceof Coupon && $data['status'] == 1) {
            return [
                'order_id' => $orderId,
                'order_details_id' => $orderDetailsId,
                'reward_type' => 'coupon',
                'reward_amount' => $data['individual_coupon_discount'] ?? 0,
                'reward_details' => $data,
                'reward_delivered' => 1,
            ];
        }
        if ($type === 'loyalty_point' && is_array($data) && isset($data['individual_loyalty_point'])) {
            return [
                'order_id' => $orderId,
                'order_details_id' => $orderDetailsId,
                'reward_type' => 'loyalty_point',
                'reward_amount' => $data['individual_loyalty_point'] ?? 0,
                'reward_details' => $data,
                'reward_delivered' => 0,
            ];
        }

        return [];
    }

    public static function getEditOrderNotificationInfo(string $vendorType, int $vendorId, object|array $order = [], object|array $data = [], mixed $customer = null): array
    {
        $orderPlacedNotificationEvents = [];
        if ($vendorType == 'seller' && $data['edit_by'] == 'admin') {
            $seller = Seller::find($vendorId);
            if ($seller) {
                $orderPlacedNotificationEvents[] = [
                    'notification' => true,
                    'notificationData' => (object) [
                        'key' => 'order_edit_message',
                        'type' => 'seller',
                        'order' => $order,
                    ],
                ];
            }
        }
        if ($customer != 'offline') {
            $orderPlacedNotificationEvents[] = [
                'notification' => true,
                'notificationData' => (object) [
                    'key' => 'order_edit_message',
                    'type' => 'customer',
                    'order' => $order,
                ],
            ];
        }

        return $orderPlacedNotificationEvents;
    }

    public static function verifyCartListMinimumOrderAmount($request, $cart_group_id = null): array
    {
        $user = Helpers::getCustomerInformation($request);
        $status = 1;
        $amount = 0;
        $shippingCost = 0;
        $messages = [];
        $minimumOrderAmount = 0;
        $minimumOrderAmountStatus = getWebConfig(name: 'minimum_order_amount_status');
        $minimumOrderAmountBySeller = getWebConfig(name: 'minimum_order_amount_by_seller');
        $inhouseMinimumOrderAmount = getWebConfig(name: 'minimum_order_amount');
        $decimal_point_settings = getWebConfig(name: 'decimal_point_settings');

        if ($minimumOrderAmountStatus) {
            $query = Cart::whereHas('product', function ($query) {
                return $query->active();
            })->with(['seller', 'allProducts' => function ($query) {
                return $query->active()->with(['reviews' => function ($query) {
                    return $query->active();
                }]);
            }])
                ->where([
                    'customer_id' => ($user == 'offline' ? (session('guest_id') ?? $request->guest_id) : $user['id']),
                    'is_guest' => ($user == 'offline' ? 1 : '0'),
                    'is_checked' => 1,
                ]);

            if ($cart_group_id) {
                $cartItem = $query->where('cart_group_id', $cart_group_id)->first();

                if (isset($cartItem) && $cartItem->allProducts) {
                    if ($cartItem->allProducts->added_by == 'admin') {
                        $minimumOrderAmount = $inhouseMinimumOrderAmount;
                    } else {
                        $minimumOrderAmount = $minimumOrderAmountBySeller ? ($cartItem?->seller?->minimum_order_amount ?? 0) : 0;
                    }

                    $shippingCost = CartManager::get_shipping_cost(groupId: $cart_group_id, type: 'checked');
                    $newAmount = CartManager::cart_grand_total(cartGroupId: $cart_group_id, type: 'checked') - $shippingCost;
                    $status = $minimumOrderAmount > $newAmount ? 0 : 1;

                    if ($minimumOrderAmount > $newAmount) {
                        $status = 0;
                        $shopIdentity = $cartItem->allProducts->added_by == 'admin' ? getInHouseShopConfig(key: 'name') : $cartItem->seller->shop->name;
                        if (isset($request['payment_request_from']) && $request['payment_request_from'] == 'app') {
                            $messages[] = translate('Please complete minimum Order Amount').' '.translate('For').' '.$shopIdentity;
                        } else {
                            $messages[] = translate('The minimum order amount for :shop is :amount', ['amount' => webCurrencyConverter(amount: $minimumOrderAmount), 'shop' => $shopIdentity]);
                        }
                    }
                    $amount = $amount + $newAmount;
                }
            } else {
                $cartGroups = $query->get()->groupBy('cart_group_id');
                foreach ($cartGroups as $group_key => $cart_group) {
                    $cartGroupFirstItem = $cart_group->first();
                    $seller = $cartGroupFirstItem->seller_is;
                    if ($seller == 'admin') {
                        $minimumOrderAmount = $inhouseMinimumOrderAmount;
                    } else {
                        $minimumOrderAmount = $minimumOrderAmountBySeller ? ($cartGroupFirstItem?->seller?->minimum_order_amount ?? 0) : 0;
                    }

                    $shippingCost = CartManager::get_shipping_cost(groupId: $group_key, type: 'checked');
                    $newAmount = CartManager::cart_grand_total(cartGroupId: $group_key, type: 'checked') - $shippingCost;

                    if ($minimumOrderAmount > $newAmount) {
                        $status = 0;
                        $shopIdentity = $seller == 'admin' ? getInHouseShopConfig(key: 'name') : $cartGroupFirstItem->seller->shop->name;
                        if (isset($request['payment_request_from']) && $request['payment_request_from'] == 'app') {
                            $messages[] = translate('Please complete minimum Order Amount').' '.translate('For').' '.$shopIdentity;
                        } else {
                            $messages[] = translate('The minimum order amount for :shop is :amount', ['amount' => webCurrencyConverter(amount: $minimumOrderAmount), 'shop' => $shopIdentity]);
                        }
                    }
                    $amount = $amount + $newAmount;
                }
            }
        }

        return [
            'minimum_order_amount' => $minimumOrderAmount ?? 0,
            'amount' => $amount ? floatval($amount) : 0,
            'status' => $status,
            'messages' => $messages,
            'shippingCost' => $shippingCost ?? 0,
            'cart_group_id' => $cart_group_id ?? null,
        ];
    }

    public static function checkSingleProductMinimumOrderAmountVerify($request, $product, $totalAmount): array
    {
        $status = 1;
        $message = '';
        $minimumOrderAmount = 0;
        $minimumOrderAmountStatus = getWebConfig(name: 'minimum_order_amount_status');
        $minimumOrderAmountBySeller = getWebConfig(name: 'minimum_order_amount_by_seller');
        $inhouseMinimumOrderAmount = getWebConfig(name: 'minimum_order_amount');

        if ($minimumOrderAmountStatus) {
            if ($product->added_by == 'admin') {
                $minimumOrderAmount = $inhouseMinimumOrderAmount;
            } else {
                $minimumOrderAmount = $minimumOrderAmountBySeller ? ($product->seller->minimum_order_amount ?? 0) : 0;
            }
            $status = $minimumOrderAmount > $totalAmount ? 0 : 1;

            if ($minimumOrderAmount > $totalAmount) {
                $shopIdentity = $product->added_by == 'admin' ? getInHouseShopConfig(key: 'name') : $product->seller->shop->name;
                $message = translate('The minimum order amount for :shop is :amount', ['amount' => webCurrencyConverter(amount: $minimumOrderAmount), 'shop' => $shopIdentity]);
            }
        }

        return [
            'minimum_order_amount' => $minimumOrderAmount,
            'amount' => $totalAmount,
            'added_by' => $product->added_by,
            'status' => $status,
            'message' => $message,
        ];
    }

    public static function getFreeDeliveryOrderAmountArray($cart_group_id = null): array
    {
        $freeDeliveryData = [
            'amount' => 0,
            'percentage' => 0,
            'amount_need' => 0,
            'shipping_cost_saved' => 0,
            'cart_id' => $cart_group_id,
        ];

        $freeDeliveryData['status'] = (int) (getWebConfig(name: 'free_delivery_status') ?? 0);
        $freeDeliveryData['responsibility'] = (string) getWebConfig(name: 'free_delivery_responsibility');
        $freeDeliveryOverAmount = (float) getWebConfig(name: 'free_delivery_over_amount');
        $freeDeliveryOverAmountSeller = (float) getWebConfig(name: 'free_delivery_over_amount_seller');

        if ($freeDeliveryData['status'] && $cart_group_id) {
            $getCartList = Cart::whereHas('product', function ($query) {
                return $query->active();
            })->where(['product_type' => 'physical', 'cart_group_id' => $cart_group_id, 'is_checked' => 1])->first();

            if ($getCartList) {
                if ($getCartList->seller_is == 'admin') {
                    $inHouseFreeDeliveryStatus = app(BusinessSettingService::class)
                        ->findBy(params: ['type' => BusinessSettingService::IN_HOUSE_FREE_DELIVERY_SETTINGS[BusinessModule::RETAIL]['status']])?->value;
                    $isInHouseFreeDeliveryActive = $inHouseFreeDeliveryStatus === null
                        ? $freeDeliveryOverAmount > 0
                        : (bool) $inHouseFreeDeliveryStatus;

                    $freeDeliveryData['amount'] = $freeDeliveryOverAmount;
                    $freeDeliveryData['status'] = $isInHouseFreeDeliveryActive && $freeDeliveryOverAmount > 0 ? 1 : 0;
                } else {
                    $seller = Seller::where('id', $getCartList->seller_id)->first();
                    $freeDeliveryData['status'] = $seller->free_delivery_status ?? 0;

                    if ($freeDeliveryData['responsibility'] == 'admin') {
                        $freeDeliveryData['amount'] = $freeDeliveryOverAmountSeller;
                        $freeDeliveryData['status'] = $freeDeliveryOverAmountSeller > 0 ? 1 : 0;
                    }

                    if ($freeDeliveryData['responsibility'] == 'seller' && $freeDeliveryData['status'] == 1) {
                        $freeDeliveryData['amount'] = $seller->free_delivery_over_amount;
                        $freeDeliveryData['status'] = $seller->free_delivery_over_amount > 0 ? 1 : 0;
                    }
                }

                $amount = CartManager::getCartGrandTotalWithoutShippingCharge(cartGroupId: $getCartList->cart_group_id, type: 'checked');
                $freeDeliveryData['amount_need'] = $freeDeliveryData['amount'] - $amount;
                $freeDeliveryData['percentage'] = ($freeDeliveryData['amount'] > 0) && $amount > 0 && ($freeDeliveryData['amount'] >= $amount) ? number_format(($amount / $freeDeliveryData['amount']) * 100) : 100;
                if ($freeDeliveryData['status'] == 1 && $freeDeliveryData['percentage'] == 100) {
                    $freeDeliveryData['shipping_cost_saved'] = CartManager::get_shipping_cost(groupId: $getCartList->cart_group_id, type: 'checked');
                }
            } else {
                $freeDeliveryData['status'] = 0;
            }
        }

        return $freeDeliveryData;
    }

    public static function getOrderTotalPriceSummary($order): array
    {
        $itemPrice = 0;
        $subTotal = 0;
        $itemDiscount = 0;
        $totalProductPrice = 0;
        $couponDiscount = 0;
        $referAndEarnDiscount = 0;
        $deliveryFeeDiscount = 0;
        $totalItemQuantity = 0;
        $editedTotalPaidAmount = 0;

        foreach ($order->details as $detailKey => $detail) {
            $itemPrice += $detail['price'] * $detail['qty'];
            $subTotal += $detail['price'] * $detail['qty'];
            $totalProductPrice += ($detail['price'] * $detail['qty']);
            $itemDiscount += $detail['discount'];
            $totalItemQuantity += $detail['qty'];
        }
        $total = $itemPrice - $itemDiscount;
        $shipping = $order['shipping_cost'];

        if ($order['extra_discount_type'] == 'percent') {
            $extraDiscount = (($totalProductPrice - $itemDiscount - (isset($order['discount_amount']) ? $order['discount_amount'] : 0)) / 100) * $order['extra_discount'];
        } else {
            $extraDiscount = $order['extra_discount'];
        }

        if (isset($order['discount_amount'])) {
            $couponDiscount = $order['discount_amount'];
        }
        if (isset($order['refer_and_earn_discount'])) {
            $referAndEarnDiscount = $order['refer_and_earn_discount'];
        }
        if ($order['is_shipping_free'] == 1) {
            $deliveryFeeDiscount = $shipping;
        }

        $totalAmount = ($total + $shipping - $extraDiscount - $couponDiscount - $referAndEarnDiscount + $order['total_tax_amount']);

        if ($order['edit_due_amount'] > 0) {
            $editedTotalPaidAmount = $totalAmount - $order['edit_due_amount'];
        } elseif ($order['edit_return_amount'] > 0) {
            $editedTotalPaidAmount = $totalAmount + $order['edit_return_amount'];
        }

        return [
            'itemPrice' => $itemPrice,
            'itemDiscount' => $itemDiscount,
            'extraDiscount' => $extraDiscount,
            'subTotal' => $subTotal - $itemDiscount - ($order['is_shipping_free'] == 1 ? 0 : $extraDiscount),
            'couponDiscount' => $couponDiscount,
            'referAndEarnDiscount' => $referAndEarnDiscount,
            'taxTotal' => $order['total_tax_amount'],
            'tax_model' => $order['tax_model'],
            'shippingTotal' => $shipping,
            'deliveryFeeDiscount' => $deliveryFeeDiscount,
            'totalItemQuantity' => $totalItemQuantity,
            'totalAmount' => $totalAmount,
            'totalTaxAmount' => $order['total_tax_amount'],
            'paidAmount' => $order['paid_amount'],
            'changeAmount' => ($order['paid_amount'] - $totalAmount),
            'due_amount_after_edit' => $order['edit_due_amount'],
            'edited_total_paid_amount' => $editedTotalPaidAmount,
        ];
    }

    public static function getTrackOrderStatusHistory(int $orderId, bool $isOrderOnlyDigital): array
    {
        $statusHistory = OrderStatusHistory::where('order_id', $orderId)
            ->orderBy('created_at', 'asc')
            ->get()
            ->unique('status')
            ->keyBy('status');

        $order = Order::where('id', $orderId)->select('created_at')->first();

        if (! $isOrderOnlyDigital) {
            $orderTracking = [
                'order_placed' => ['key' => 'order_placed', 'label' => translate('Order Placed'), 'status' => true, 'date_time' => $order->created_at],
                'order_confirmed' => ['key' => 'order_confirmed', 'label' => translate('Order confirmed'), 'status' => false, 'date_time' => null],
                'preparing_for_shipment' => ['key' => 'preparing_for_shipment', 'label' => translate('Preparing for shipment'), 'status' => false, 'date_time' => null],
                'order_is_on_the_way' => ['key' => 'order_is_on_the_way', 'label' => translate('Order is on the way'), 'status' => false, 'date_time' => null],
                'order_delivered' => ['key' => 'order_delivered', 'label' => translate('Order Delivered'), 'status' => false, 'date_time' => null],
                'order_returned' => ['key' => 'order_returned', 'label' => translate('Order returned'), 'status' => false, 'date_time' => null],
                'order_failed' => ['key' => 'order_failed', 'label' => translate('Order failed'), 'status' => false, 'date_time' => null],
                'order_canceled' => ['key' => 'order_canceled', 'label' => translate('Order canceled'), 'status' => false, 'date_time' => null],
            ];

            $statusMapping = [
                'order_placed' => 'pending',
                'order_confirmed' => 'confirmed',
                'preparing_for_shipment' => 'processing',
                'order_is_on_the_way' => 'out_for_delivery',
                'order_delivered' => 'delivered',
                'order_returned' => 'returned',
                'order_failed' => 'failed',
                'order_canceled' => 'canceled',
            ];
        } else {
            $orderTracking = [
                'order_placed' => ['key' => 'order_placed', 'label' => translate('Order Placed'), 'status' => true, 'date_time' => $order->created_at],
                'order_confirmed' => ['key' => 'order_confirmed', 'label' => translate('Order confirmed'), 'status' => false, 'date_time' => null],
                'order_delivered' => ['key' => 'order_delivered', 'label' => translate('Order Delivered'), 'status' => false, 'date_time' => null],
            ];

            $statusMapping = [
                'order_placed' => 'pending',
                'order_confirmed' => 'confirmed',
                'order_delivered' => 'delivered',
            ];
        }

        foreach ($orderTracking as $statusKey => &$statusData) {
            if (isset($statusMapping[$statusKey]) && isset($statusHistory[$statusMapping[$statusKey]])) {
                $statusData['status'] = true;
                $statusData['date_time'] = $statusHistory[$statusMapping[$statusKey]]->created_at;
            }
        }
        unset($statusData);

        $statusKeys = array_keys($orderTracking);

        $terminalStatuses = ['order_canceled', 'order_returned', 'order_failed'];

        $activeTerminalStatus = null;
        $terminalIndex = -1;
        foreach ($terminalStatuses as $terminalStatus) {
            if (isset($orderTracking[$terminalStatus]) && $orderTracking[$terminalStatus]['status'] === true) {
                $activeTerminalStatus = $terminalStatus;
                $terminalIndex = array_search($terminalStatus, $statusKeys);
                break;
            }
        }

        if ($activeTerminalStatus !== null) {
            if (isset($orderTracking['order_delivered'])) {
                $orderTracking['order_delivered']['status'] = false;
                $orderTracking['order_delivered']['date_time'] = null;
            }
            $lastActualCompletedIndex = -1;

            for ($i = 0; $i < $terminalIndex; $i++) {
                if (! in_array($statusKeys[$i], $terminalStatuses)
                    && $statusKeys[$i] !== 'order_delivered'
                    && isset($orderTracking[$statusKeys[$i]])
                    && is_array($orderTracking[$statusKeys[$i]])
                    && $orderTracking[$statusKeys[$i]]['status'] === true
                    && $orderTracking[$statusKeys[$i]]['date_time'] !== null) {
                    $lastActualCompletedIndex = $i;
                }
            }

            if ($lastActualCompletedIndex >= 0) {
                $backfillDateTime = $orderTracking[$statusKeys[$lastActualCompletedIndex]]['date_time'];

                for ($j = 0; $j < $lastActualCompletedIndex; $j++) {
                    if (is_array($orderTracking[$statusKeys[$j]])
                        && $orderTracking[$statusKeys[$j]]['status'] === false
                        && $statusKeys[$j] !== 'order_delivered'
                        && ! in_array($statusKeys[$j], $terminalStatuses)) {
                        $orderTracking[$statusKeys[$j]]['status'] = true;
                        $orderTracking[$statusKeys[$j]]['date_time'] = $backfillDateTime;
                    }
                }
            }

            if ($lastActualCompletedIndex >= 0) {
                for ($j = $lastActualCompletedIndex + 1; $j < $terminalIndex; $j++) {
                    if ($statusKeys[$j] !== 'order_delivered' && ! in_array($statusKeys[$j], $terminalStatuses)) {
                        $orderTracking[$statusKeys[$j]]['status'] = false;
                        $orderTracking[$statusKeys[$j]]['date_time'] = null;
                    }
                }
            }

            foreach ($terminalStatuses as $terminalStatus) {
                if ($terminalStatus !== $activeTerminalStatus && isset($orderTracking[$terminalStatus])) {
                    $orderTracking[$terminalStatus]['status'] = false;
                    $orderTracking[$terminalStatus]['date_time'] = null;
                }
            }

        } else {

            $lastCompletedIndex = null;

            for ($i = count($statusKeys) - 1; $i >= 0; $i--) {
                if ($orderTracking[$statusKeys[$i]]['status'] === true) {
                    $lastCompletedIndex = $i;
                    break;
                }
            }

            if ($lastCompletedIndex !== null) {
                for ($j = 0; $j < $lastCompletedIndex; $j++) {
                    if ($orderTracking[$statusKeys[$j]]['status'] === false) {
                        $orderTracking[$statusKeys[$j]]['status'] = true;
                        $orderTracking[$statusKeys[$j]]['date_time'] = $orderTracking[$statusKeys[$lastCompletedIndex]]['date_time'];
                    }
                }
            }
        }

        $withDate = [];
        $withoutDate = [];
        foreach ($statusKeys as $statusKey) {
            if (isset($orderTracking[$statusKey]) && is_array($orderTracking[$statusKey]) && $orderTracking[$statusKey]['date_time'] !== null) {
                $withDate[$statusKey] = $orderTracking[$statusKey];
            } elseif (isset($orderTracking[$statusKey]) && is_array($orderTracking[$statusKey])) {
                $withoutDate[$statusKey] = $orderTracking[$statusKey];
            }
        }

        return [
            'history' => $withDate + $withoutDate,
            'is_digital_order' => $isOrderOnlyDigital,
        ];
    }

    public static function sendPushNotificationAfterDuePayment($order): void
    {
        $orderEditNotificationEvent = [];
        if ($order['seller_is'] == 'seller') {
            $seller = Seller::find($order['seller_id']);
            if ($seller) {
                $orderEditNotificationEvent[] = [
                    'notification' => true,
                    'notificationData' => (object) [
                        'key' => 'order_edit_due_payment_message',
                        'type' => 'seller',
                        'order' => $order,
                    ],
                ];
            }
        }

        foreach ($orderEditNotificationEvent as $orderEditDuePaymentEvent) {
            if (! empty($orderEditDuePaymentEvent)) {
                event(new OrderEditDuePaymentEvent(notification: $orderEditDuePaymentEvent['notificationData']));
            }
        }
    }
}

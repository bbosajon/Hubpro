<?php

namespace App\View\Composers\Web;

use App\Services\New\CartService;
use App\Services\New\CouponService;
use App\Services\New\OrderService;
use App\Services\New\ReferralCustomerService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\View\View;

class CartSummaryComposer
{
    private const HEADER_REQUEST_KEY = 'cart_header_summary';

    private const ORDER_SUMMARY_REQUEST_KEY = 'cart_order_summary';

    public function __construct(
        private readonly CartService $cartService,
        private readonly CouponService $couponService,
        private readonly OrderService $orderService,
        private readonly ReferralCustomerService $referralCustomerService,
    ) {}

    public function composeHeader(View $view): void
    {
        $view->with('headerCartSummary', $this->rememberForRequest(
            key: self::HEADER_REQUEST_KEY,
            resolver: fn (): array => $this->buildHeaderSummary(),
        ));
    }

    public function composeOrderSummary(View $view): void
    {
        $view->with('cartSummary', $this->rememberForRequest(
            key: self::ORDER_SUMMARY_REQUEST_KEY,
            resolver: fn (): array => $this->buildOrderSummary(),
        ));
    }

    private function buildHeaderSummary(): array
    {
        $customerId = auth('customer')->id();
        $sessionGuestId = session('guest_id');
        $appliedCoupon = $this->getHeaderAppliedCoupon(
            customerId: $customerId,
            sessionGuestId: $sessionGuestId,
            requestGuestId: request('guest_id'),
        );

        return $this->cartService->getHeaderCartSummary(
            customerId: $customerId,
            guestId: $sessionGuestId,
            couponDiscount: $appliedCoupon === null ? 0 : (float) $appliedCoupon['result']['discount'],
            couponType: $appliedCoupon === null ? null : $appliedCoupon['result']['coupon']->coupon_type,
        );
    }

    /** @return array{code: string, result: array<string, mixed>, group_shipping_costs: array<string, float|int|string>, order_group_count: int}|null */
    private function getHeaderAppliedCoupon(?int $customerId, mixed $sessionGuestId, mixed $requestGuestId): ?array
    {
        if ($customerId === null || $this->getSessionCouponCode() === '') {
            return null;
        }

        $appliedCoupon = $this->cartService->withoutPersistingRefresh(fn (): ?array => $this->calculateSessionCoupon(
            customerId: $customerId,
            requestGuestId: $requestGuestId,
            checkedItems: $this->cartService->getRefreshedCartItemList(
                customerId: $customerId,
                sessionGuestId: $sessionGuestId,
                requestGuestId: $requestGuestId,
                type: CartService::TYPE_CHECKED,
            ),
        ));

        return $appliedCoupon !== null && $appliedCoupon['result']['reason'] === null ? $appliedCoupon : null;
    }

    private function rememberForRequest(string $key, callable $resolver): array
    {
        $attributes = request()->attributes;

        if (! $attributes->has($key)) {
            $attributes->set($key, $resolver());
        }

        return $attributes->get($key);
    }

    private function buildOrderSummary(): array
    {
        $customerId = auth('customer')->id();
        $sessionGuestId = session('guest_id');
        $requestGuestId = request('guest_id');

        return $this->cartService->withoutPersistingRefresh(function () use ($customerId, $sessionGuestId, $requestGuestId): array {
            $checkedItems = $this->cartService->getRefreshedCartItemList(
                customerId: $customerId,
                sessionGuestId: $sessionGuestId,
                requestGuestId: $requestGuestId,
                type: CartService::TYPE_CHECKED,
            );
            $checkedItemsByGroup = $checkedItems->groupBy('cart_group_id');
            $coupon = $this->getCouponDiscounts(
                customerId: $customerId,
                requestGuestId: $requestGuestId,
                checkedItems: $checkedItems,
            );
            $groupCouponDiscounts = $coupon['groups'];
            $referralBases = $this->cartService->getReferralDiscountBases(
                cartItems: $checkedItems,
                totalCouponDiscount: $coupon['total'],
                groupCouponDiscounts: $groupCouponDiscounts,
            );
            $referralCustomer = $this->referralCustomerService->findRedeemableForCustomer(
                customerId: $customerId,
                completedOrderCount: $customerId === null || $checkedItemsByGroup->isEmpty() ? 0 : $this->orderService->count(filters: [
                    'customer_id' => $customerId,
                    'order_status' => OrderService::STATUS_DELIVERED,
                    'payment_status' => OrderService::PAYMENT_STATUS_PAID,
                    'order_type' => OrderService::ORDER_TYPE_DEFAULT,
                ]),
            );

            $groupReferralDiscounts = [];

            foreach ($referralBases['group_amounts'] as $cartGroupId => $groupAmount) {
                $groupReferralDiscounts[$cartGroupId] = $this->referralCustomerService->calculateReferralDiscount(
                    referralCustomer: $referralCustomer,
                    totalAmount: $referralBases['total_amount'],
                    groupAmount: $groupAmount,
                );
            }

            $cartSummary = $this->cartService->getCartSummary(
                customerId: $customerId,
                sessionGuestId: $sessionGuestId,
                requestGuestId: $requestGuestId,
                groupCouponDiscounts: $groupCouponDiscounts,
                groupReferralDiscounts: $groupReferralDiscounts,
                couponDiscount: (float) $coupon['total'],
                couponType: $coupon['type'],
                shippingAddressId: session('address_id') ?: 0,
                billingAddressId: session('billing_address_id') ?: 0,
            );

            return [
                ...$cartSummary,
                'coupon_code' => $coupon['code'],
                'coupon_type' => $coupon['type'],
                'rejected_coupon_code' => $coupon['rejected_code'],
            ];
        });
    }

    /** @return array{groups: array<string, array<string, mixed>>, total: float|int, type: ?string, code: ?string, rejected_code: ?string} */
    private function getCouponDiscounts(?int $customerId, mixed $requestGuestId, Collection $checkedItems): array
    {
        $appliedCoupon = $this->calculateSessionCoupon(customerId: $customerId, requestGuestId: $requestGuestId, checkedItems: $checkedItems);

        if ($appliedCoupon === null) {
            return ['groups' => [], 'total' => 0, 'type' => null, 'code' => null, 'rejected_code' => null];
        }

        $cartCoupon = $appliedCoupon['result'];

        if ($cartCoupon['reason'] !== null) {
            return ['groups' => [], 'total' => 0, 'type' => null, 'code' => null, 'rejected_code' => $appliedCoupon['code']];
        }

        $groupCouponDiscounts = [];

        foreach ($checkedItems->groupBy('cart_group_id') as $cartGroupId => $groupCartItems) {
            $groupCouponDiscounts[$cartGroupId] = $this->couponService->calculateGroupCouponDiscount(
                couponCode: $appliedCoupon['code'],
                customerId: $customerId,
                customerCouponOrderGroupCount: $appliedCoupon['order_group_count'],
                applicableAmount: $cartCoupon['total_cart_amount'],
                discountAmount: $cartCoupon['discount'],
                groupCartItems: $groupCartItems,
                groupShippingCost: (float) ($appliedCoupon['group_shipping_costs'][$cartGroupId] ?? 0),
            );
        }

        return [
            'groups' => $groupCouponDiscounts,
            'total' => $cartCoupon['discount'],
            'type' => $cartCoupon['coupon']->coupon_type,
            'code' => $cartCoupon['coupon']->code,
            'rejected_code' => null,
        ];
    }

    /** @return array{code: string, result: array<string, mixed>, group_shipping_costs: array<string, float|int|string>, order_group_count: int}|null */
    private function calculateSessionCoupon(?int $customerId, mixed $requestGuestId, Collection $checkedItems): ?array
    {
        $couponCode = $this->getSessionCouponCode();

        if ($couponCode === '' || $customerId === null || $checkedItems->isEmpty()) {
            return null;
        }

        $groupShippingCosts = $this->cartService->getGroupShippingCosts(
            customerId: $customerId,
            requestGuestId: $requestGuestId,
            cartGroupIds: $checkedItems->groupBy('cart_group_id')->keys()->map(fn ($cartGroupId): string => (string) $cartGroupId)->all(),
        );
        $couponOrderGroupCount = $this->orderService->countOrderGroups(filters: ['customer_id' => $customerId, 'coupon_code' => $couponCode]);

        return [
            'code' => $couponCode,
            'result' => $this->couponService->calculateCartCouponDiscount(
                couponCode: $couponCode,
                customerId: $customerId,
                customerCouponOrderGroupCount: $couponOrderGroupCount,
                customerOrderCount: $this->orderService->count(filters: ['customer_id' => $customerId]),
                cartItems: $checkedItems,
                groupShippingCosts: $groupShippingCosts,
            ),
            'group_shipping_costs' => $groupShippingCosts,
            'order_group_count' => $couponOrderGroupCount,
        ];
    }

    private function getSessionCouponCode(): string
    {
        return is_scalar(session('coupon_code')) ? (string) session('coupon_code') : '';
    }
}

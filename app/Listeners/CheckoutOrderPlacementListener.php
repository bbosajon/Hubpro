<?php

namespace App\Listeners;

use App\Events\CheckoutCartStateRequestedEvent;
use App\Events\CheckoutOrdersPlacingEvent;
use App\Events\CustomerWalletDebitRequestedEvent;
use App\Exceptions\InsufficientWalletBalanceException;
use App\Services\New\AdminService;
use App\Services\New\BusinessSettingService;
use App\Services\New\CartService;
use App\Services\New\CouponService;
use App\Services\New\CustomerService;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\OrderDetailsRewardsService;
use App\Services\New\OrderPlacementService;
use App\Services\New\OrderService;
use App\Services\New\ReferralCustomerService;
use App\Services\New\ShippingAddressService;
use App\Services\New\VendorService;
use App\Services\New\WalletTransactionService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CheckoutOrderPlacementListener
{
    private const AMOUNT_TOLERANCE = 0.01;

    private const REASON_ALREADY_PLACED = 'already_placed';

    private const REASON_CART_CHANGED = 'cart_changed';

    private const REASON_AMOUNT_MISMATCH = 'amount_mismatch';

    private const PLACEMENT_LOCK_SECONDS = 120;

    private const PLACEMENT_LOCK_WAIT_SECONDS = 30;

    public function __construct(
        private readonly OrderPlacementService $orderPlacementService,
        private readonly CartService $cartService,
        private readonly CouponService $couponService,
        private readonly ShippingAddressService $shippingAddressService,
        private readonly VendorService $vendorService,
        private readonly AdminService $adminService,
        private readonly CustomerService $customerService,
        private readonly ReferralCustomerService $referralCustomerService,
        private readonly BusinessSettingService $businessSettingService,
        private readonly WalletTransactionService $walletTransactionService,
        private readonly LedgerPostingService $ledgerPostingService,
    ) {}

    public function handle(CheckoutOrdersPlacingEvent $event): void
    {
        $event->placement = $this->withPlacementLock(
            ownerId: $event->orderCustomer['id'],
            isGuest: (bool) $event->orderCustomer['is_guest'],
            placement: function () use ($event): array {
                if ($this->orderPlacementService->isTransactionPlaced(transactionRef: (string) ($event->orderData['transaction_ref'] ?? ''))) {
                    $this->reportUnplacedPayment(event: $event, reason: self::REASON_ALREADY_PLACED);

                    return $this->emptyPlacement();
                }

                return $this->placeResolvedOrders(event: $event);
            },
        );
    }

    /** @return array{order_ids: array<int, int>, forget_session_keys: array<int, string>, coupon_session: array<string, mixed>|null} */
    private function placeResolvedOrders(CheckoutOrdersPlacingEvent $event): array
    {
        $customer = $event->customer;
        $requestGuestId = $event->requestGuestId;
        $orderData = $event->orderData;
        $checkoutSession = $event->checkoutSession;

        $cartState = $this->getCartState(
            customer: $customer,
            requestGuestId: $requestGuestId,
            checkoutSession: $checkoutSession,
            couponCode: $orderData['coupon_code'] ?? ($checkoutSession['coupon_code'] ?? ''),
            shippingAddressId: $orderData['address_id'] ?? $checkoutSession['address_id'],
            billingAddressId: $orderData['billing_address_id'] ?? $checkoutSession['billing_address_id'],
        );

        $couponSession = $cartState['coupon_session'];
        $checkoutSession = [...$checkoutSession, 'coupon_code' => null, ...($couponSession ?? [])];
        $vendorWiseCartList = $this->withAdminCommissions(
            vendorWiseCartList: $cartState['vendor_carts'],
            couponCode: $checkoutSession['coupon_code'],
        );

        $quoteReason = $this->getQuoteMismatchReason(event: $event, vendorWiseCartList: $vendorWiseCartList);

        if ($quoteReason !== null) {
            $this->reportUnplacedPayment(event: $event, reason: $quoteReason);

            return $this->emptyPlacement();
        }

        $placement = DB::transaction(callback: fn (): array => $this->persistPlacedOrders(
            vendorWiseCartList: $vendorWiseCartList,
            customer: $customer,
            orderCustomer: $event->orderCustomer,
            orderData: ['coupon_code' => $checkoutSession['coupon_code']] + $orderData + ['order_note' => $checkoutSession['order_note']],
            checkoutSession: $checkoutSession,
            isWalletPayment: $event->isWalletPayment,
        ), attempts: 2);

        return [
            'order_ids' => $placement['order_ids'],
            'forget_session_keys' => $placement['forget_session_keys'],
            'coupon_session' => $couponSession,
        ];
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $vendorWiseCartList
     * @param  array{id: int|string|null, is_guest: int}  $orderCustomer
     * @param  array<string, mixed>  $orderData
     * @param  array<string, mixed>  $checkoutSession
     * @return array{order_ids: array<int, int>, order_group_id: string, forget_session_keys: array<int, string>}
     */
    private function persistPlacedOrders(
        array $vendorWiseCartList,
        ?Model $customer,
        array $orderCustomer,
        array $orderData,
        array $checkoutSession,
        bool $isWalletPayment,
    ): array {
        $firstVendorCart = $vendorWiseCartList[array_key_first($vendorWiseCartList)] ?? null;
        $walletDebitAmount = $isWalletPayment ? $this->cartService->getPayableAmount(vendorWiseCartList: $vendorWiseCartList) : null;

        if ($walletDebitAmount !== null) {
            $this->ensureWalletCovers(customer: $customer, amount: $walletDebitAmount);
        }

        $placement = $this->orderPlacementService->placeOrders(
            vendorWiseCartList: $vendorWiseCartList,
            orderCustomer: $orderCustomer,
            customer: $customer,
            orderData: $orderData,
            loyaltyPointSettings: $this->businessSettingService->getValuesByTypes(types: OrderDetailsRewardsService::LOYALTY_POINT_SETTING_KEYS),
            coupon: $this->findCheckoutCoupon(couponCode: $checkoutSession['coupon_code']),
            shippingAddress: $firstVendorCart === null ? null : $this->shippingAddressService->find(id: $firstVendorCart['shipping_address_id']),
            billingAddress: $firstVendorCart === null ? null : $this->shippingAddressService->find(id: $firstVendorCart['billing_address_id']),
            inHouseAdmin: $this->adminService->find(id: CartService::IN_HOUSE_CART_SELLER_ID),
        );

        if ($customer !== null) {
            $this->markReferralUsed(
                customer: $customer,
                orderIds: $placement['order_ids'],
                isReferralDiscountApplied: (float) collect($vendorWiseCartList)->sum('refer_and_earn_discount') > 0,
            );
        }

        if ($walletDebitAmount !== null) {
            $this->debitCustomerWallet(customerId: $customer->id, amount: $walletDebitAmount);
        }

        if ($orderData['payment_status'] == OrderService::PAYMENT_STATUS_PAID) {
            foreach ($placement['order_ids'] as $orderId) {
                $this->creditReferrerBonusForFirstOrder(orderId: $orderId);
            }
        }

        return $placement;
    }

    /**
     * @param  array<string, mixed>  $checkoutSession
     * @return array{vendor_carts: array<int, array<string, mixed>>, coupon_session: array<string, mixed>|null}
     */
    private function getCartState(?Model $customer, int|string|null $requestGuestId, array $checkoutSession, ?string $couponCode, mixed $shippingAddressId, mixed $billingAddressId): array
    {
        $state = new CheckoutCartStateRequestedEvent(
            customer: $customer,
            requestGuestId: $requestGuestId,
            checkoutSession: $checkoutSession,
            couponCode: $couponCode,
            shippingAddressId: $shippingAddressId,
            billingAddressId: $billingAddressId,
        );

        event($state);

        return $state->cartState;
    }

    /**
     * @param  array<int, array<string, mixed>>  $vendorWiseCartList
     * @return array<int, array<string, mixed>>
     */
    private function withAdminCommissions(array $vendorWiseCartList, ?string $couponCode): array
    {
        $coupon = $this->findCheckoutCoupon(couponCode: $couponCode);

        foreach ($vendorWiseCartList as $index => $vendorCart) {
            $vendorWiseCartList[$index]['admin_commission'] = $this->orderPlacementService->calculateAdminCommission(
                groupCartItems: $vendorCart['cart_list'],
                coupon: $coupon,
                couponDiscount: $vendorCart['coupon_discount'],
                seller: $vendorCart['seller_is'] == OrderService::SELLER_IS_SELLER ? $this->vendorService->find(id: $vendorCart['seller_id']) : null,
            );
        }

        return $vendorWiseCartList;
    }

    private function findCheckoutCoupon(mixed $couponCode): ?Model
    {
        return blank($couponCode)
            ? null
            : $this->couponService->findBy(params: ['code' => $couponCode, 'status' => CouponService::STATUS_ACTIVE]);
    }

    /** @param  array<int, int>  $orderIds */
    private function markReferralUsed(Model $customer, array $orderIds, bool $isReferralDiscountApplied): void
    {
        if ($orderIds !== []) {
            $referralCustomer = $this->referralCustomerService->findBy(params: ['user_id' => $customer['id']]);

            if ($this->referralCustomerService->shouldNotifyReferrerOfOrder(referralCustomer: $referralCustomer)) {
                $order = $this->orderPlacementService->find(id: $orderIds[0]);
                $notification = $this->orderPlacementService->getReferredCustomerOrderedNotification(order: $order);

                DB::afterCommit(fn () => $this->orderPlacementService->dispatchPlacedOrderEvents(notifications: [$notification], mails: []));
            }
        }

        if ($isReferralDiscountApplied) {
            $this->referralCustomerService->updateWhere(params: ['user_id' => $customer['id']], data: ['is_used' => 1]);
        }
    }

    private function creditReferrerBonusForFirstOrder(int $orderId): void
    {
        $order = $this->orderPlacementService->find(id: $orderId, relations: ['customer', 'seller.shop', 'deliveryMan']);

        if (! $this->referralCustomerService->isOrderEligibleForReferrerBonus(order: $order, referralEarningStatus: getWebConfig(name: BusinessSettingService::REFERRAL_EARNING_STATUS) ?? 0)) {
            return;
        }

        $referredDelivery = $this->referralCustomerService->recordReferredCustomerDelivery(customerId: $order['customer_id']);

        if ($referredDelivery['notifies_promoter']) {
            $this->orderPlacementService->dispatchStatusNotification(
                key: OrderService::NOTIFICATION_REFERRED_CUSTOMER_ORDER_DELIVERED,
                type: OrderService::NOTIFICATION_TYPE_PROMOTER,
                order: $order,
            );
        }

        if (! $referredDelivery['allows_referrer_bonus']) {
            return;
        }

        $customer = $this->customerService->find(id: $order['customer_id']);
        $referrer = $this->customerService->find(id: $customer['referred_by']);
        $completedOrderCount = $this->orderPlacementService->count(filters: [
            'customer_id' => $order['customer_id'],
            'order_status' => OrderService::STATUS_DELIVERED,
            'payment_status' => OrderService::PAYMENT_STATUS_PAID,
        ]);

        if (! $this->referralCustomerService->isReferrerBonusDue(customer: $customer, referrer: $referrer, customerCompletedOrderCount: $completedOrderCount)) {
            return;
        }

        if ($this->businessSettingService->getValueByType(type: BusinessSettingService::WALLET_STATUS) != 1) {
            return;
        }

        $this->creditReferralEarning(referrerId: (int) $referrer['id'], referredCustomerId: $order['customer_id']);
    }

    private function ensureWalletCovers(?Model $customer, float $amount): void
    {
        $lockedCustomer = $customer === null ? null : $this->customerService->findForWalletUpdate(id: $customer->id);

        if ($lockedCustomer === null || ! $this->customerService->isWalletBalanceSufficient(walletBalance: (float) $lockedCustomer->wallet_balance, payableAmount: $amount)) {
            throw new InsufficientWalletBalanceException;
        }
    }

    private function debitCustomerWallet(int $customerId, float $amount): void
    {
        $debit = new CustomerWalletDebitRequestedEvent(
            customerId: $customerId,
            amount: $amount,
            transactionType: WalletTransactionService::TRANSACTION_TYPE_ORDER_PLACE,
            reference: OrderService::WALLET_ORDER_PAYMENT_REFERENCE,
        );

        event($debit);

        if ($debit->walletTransaction === null) {
            throw $debit->failureException();
        }
    }

    private function creditReferralEarning(int $referrerId, int|string $referredCustomerId): void
    {
        $referrer = $this->customerService->findForWalletUpdate(id: $referrerId);
        $referralEarningKey = $this->ledgerPostingService->walletTransactionKey(
            transactionId: $this->walletTransactionService->getReferralEarningTransactionId(referredCustomerId: $referredCustomerId),
        );

        if ($referrer === null || $this->ledgerPostingService->isPostedForUpdate(key: $referralEarningKey)) {
            return;
        }

        $earning = $this->walletTransactionService->recordReferralEarning(
            customerId: $referrer->id,
            referredCustomerId: $referredCustomerId,
            currentBalance: (float) $referrer->wallet_balance,
            amount: $this->referralCustomerService->getReferrerEarningAmount(referredCustomerId: $referredCustomerId),
        );

        if ($earning['postingResult'] === LedgerPostingService::RESULT_POSTED) {
            $this->customerService->applyWalletTransaction(id: $referrer->id, credit: (float) $earning['entry']['credit'], debit: (float) $earning['entry']['debit'], bonus: (float) $earning['entry']['admin_bonus']);
        }
    }

    /**
     * @param  callable(): array{order_ids: array<int, int>, forget_session_keys: array<int, string>, coupon_session: array<string, mixed>|null}  $placement
     * @return array{order_ids: array<int, int>, forget_session_keys: array<int, string>, coupon_session: array<string, mixed>|null}
     */
    private function withPlacementLock(int|string|null $ownerId, bool $isGuest, callable $placement): array
    {
        if ($this->orderPlacementService->isPlacementLockNodeLocal()) {
            throw new LockTimeoutException;
        }

        return Cache::store(config('cache.lock_store'))->lock(
            name: $this->orderPlacementService->getPlacementLockKey(ownerId: $ownerId ?? 0, isGuest: $isGuest),
            seconds: self::PLACEMENT_LOCK_SECONDS,
        )->block(seconds: self::PLACEMENT_LOCK_WAIT_SECONDS, callback: $placement);
    }

    /** @param  array<int, array<string, mixed>>  $vendorWiseCartList */
    private function getQuoteMismatchReason(CheckoutOrdersPlacingEvent $event, array $vendorWiseCartList): ?string
    {
        if ($event->quotedCartGroupIds !== null && ! $this->isQuotedCartIntact(quotedCartGroupIds: $event->quotedCartGroupIds, vendorWiseCartList: $vendorWiseCartList)) {
            return self::REASON_CART_CHANGED;
        }

        if ($event->quotedAmount !== null && abs($event->quotedAmount - $this->cartService->getPayableAmount(vendorWiseCartList: $vendorWiseCartList)) > self::AMOUNT_TOLERANCE) {
            return self::REASON_AMOUNT_MISMATCH;
        }

        return null;
    }

    /**
     * @param  array<int, int|string>  $quotedCartGroupIds
     * @param  array<int, array<string, mixed>>  $vendorWiseCartList
     */
    private function isQuotedCartIntact(array $quotedCartGroupIds, array $vendorWiseCartList): bool
    {
        $quotedCartGroupIds = array_unique(array_map('strval', $quotedCartGroupIds));
        $placedCartGroupIds = array_map(static fn (array $vendorCart): string => (string) $vendorCart['cart_group_id'], $vendorWiseCartList);

        return count($placedCartGroupIds) === count($quotedCartGroupIds)
            && array_diff($quotedCartGroupIds, $placedCartGroupIds) === [];
    }

    private function reportUnplacedPayment(CheckoutOrdersPlacingEvent $event, string $reason): void
    {
        $transactionRef = (string) ($event->orderData['transaction_ref'] ?? '');

        if ($transactionRef === '') {
            return;
        }

        Log::critical('A retail digital payment was received but no order was placed', [
            'reason' => $reason,
            'transaction_ref' => $transactionRef,
            'payment_method' => $event->orderData['payment_method'] ?? null,
            'customer_id' => $event->orderCustomer['id'] ?? null,
            'quoted_amount' => $event->quotedAmount,
        ]);
    }

    /** @return array{order_ids: array<int, int>, forget_session_keys: array<int, string>, coupon_session: array<string, mixed>|null} */
    private function emptyPlacement(): array
    {
        return ['order_ids' => [], 'forget_session_keys' => [], 'coupon_session' => null];
    }
}

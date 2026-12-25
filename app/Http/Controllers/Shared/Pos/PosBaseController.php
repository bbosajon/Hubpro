<?php

namespace App\Http\Controllers\Shared\Pos;

use App\Http\Controllers\BaseController;
use App\Services\New\CustomerService;
use App\Services\New\Pos\PosCartService;
use App\Services\New\Pos\PosHoldOrderService;
use App\Services\New\ProductRetailService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

abstract class PosBaseController extends BaseController
{
    public function __construct(
        protected readonly ProductRetailService $retailProductService,
        protected readonly CustomerService $customerService,
        protected readonly PosHoldOrderService $posHoldOrderService,
    ) {}

    protected function getCartProductFilters(): array
    {
        return [];
    }

    protected function getCurrentCustomerSummary(): array
    {
        $customer = $this->customerService->findBy(params: ['id' => $this->posHoldOrderService->getCurrentCustomerId()]);

        return $this->posHoldOrderService->getCurrentCustomerSummary(customer: $customer);
    }

    protected function getCartSummary(string $cartId, ?Collection $products = null): array
    {
        $customerId = $this->posHoldOrderService->getCartCustomerId(cartId: $cartId);
        $customer = $customerId === null ? null : $this->customerService->findBy(params: ['id' => $customerId]);

        return $this->posHoldOrderService->getCartSummary(
            cartId: $cartId,
            products: $products ?? $this->getCartProducts(cartIds: [$cartId]),
            customer: $customer,
        );
    }

    protected function getHoldOrderList(): array
    {
        $cartIds = $this->posHoldOrderService->getCartNames();
        $customerIds = $this->posHoldOrderService->getCartCustomerIds(cartIds: $cartIds);
        $customers = $customerIds === [] ? collect() : $this->customerService->getList(dataLimit: 'all', filters: ['id' => $customerIds]);

        return $this->posHoldOrderService->getHoldOrderList(
            cartIds: $cartIds,
            products: $this->getCartProducts(cartIds: $cartIds),
            customers: $customers,
        );
    }

    protected function getCartProducts(array $cartIds): Collection
    {
        $productIds = $this->posHoldOrderService->getCartProductIds(cartIds: $cartIds);

        return $productIds === [] ? collect() : $this->retailProductService->getList(
            dataLimit: 'all',
            relations: ['retailDetail', 'clearanceSale' => fn ($query) => $query->active()],
            filters: ['id' => $productIds, ...$this->getCartProductFilters()],
        );
    }

    protected function releaseCartOfDeletedCustomer(): void
    {
        $customerId = $this->posHoldOrderService->getCartCustomerId(cartId: $this->posHoldOrderService->getCurrentCartId());

        if ($customerId !== null && ! $this->customerService->exists(params: ['id' => $customerId])) {
            $this->posHoldOrderService->carryCurrentCartToWalkIn();
        }
    }

    protected function getCartCustomerName(string $cartId): string
    {
        $customerId = $this->posHoldOrderService->getCartCustomerId(cartId: $cartId);
        if ($customerId === null) {
            return translate('Walk-in customer');
        }

        $customer = $this->customerService->findBy(params: ['id' => $customerId]);

        return $customer ? trim($customer['f_name'].' '.$customer['l_name']) : translate('Customer');
    }

    protected function adjustmentNoticeMessages(array $adjustments): array
    {
        return array_map(fn (string $adjustment): string => match ($adjustment) {
            PosCartService::ADJUSTMENT_COUPON_REMOVED_MIN_PURCHASE => translate('Coupon removed because the cart no longer meets its minimum purchase'),
            PosCartService::ADJUSTMENT_COUPON_REMOVED_EXCEEDS_TOTAL => translate('Coupon removed because its discount is more than the cart total'),
            PosCartService::ADJUSTMENT_EXTRA_DISCOUNT_REMOVED => translate('Extra discount removed because it is more than the cart total'),
            PosCartService::ADJUSTMENT_COUPON_REMOVED_CUSTOMER_CHANGED => translate('Coupon removed because the customer changed. Apply it again for this customer'),
        }, $adjustments);
    }

    protected function customerChangeAdjustmentNotices(array $customerChanges): array
    {
        return $this->adjustmentNoticeMessages(
            adjustments: array_values(array_intersect($customerChanges, [PosCartService::ADJUSTMENT_COUPON_REMOVED_CUSTOMER_CHANGED])),
        );
    }

    protected function customerChangeHoldNotices(array $customerChanges, int $previousCustomerId): array
    {
        if (in_array(PosHoldOrderService::CUSTOMER_CHANGE_WALK_IN_CART_HELD, $customerChanges, true)) {
            return [translate('The walk-in cart was saved to hold orders')];
        }

        if (in_array(PosHoldOrderService::CUSTOMER_CHANGE_CUSTOMER_CART_HELD, $customerChanges, true)) {
            $previousCustomer = $this->customerService->findBy(params: ['id' => $previousCustomerId]);
            $customerName = $previousCustomer ? trim($previousCustomer['f_name'].' '.$previousCustomer['l_name']) : translate('Customer');

            return [translate('Cart of :customer was saved to hold orders', ['customer' => $customerName])];
        }

        return [];
    }

    protected function findRequestedDigitalVariation(Request $request, object $product): ?object
    {
        if ($product['product_type'] != PosCartService::PRODUCT_TYPE_DIGITAL || ! $request->has('variant_key')) {
            return null;
        }

        return collect($product['digitalVariation'])->last(fn ($digitalVariation) => $digitalVariation['variant_key'] == $request['variant_key']);
    }
}

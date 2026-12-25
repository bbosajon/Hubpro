<?php

namespace App\Builder;

use App\Builder\Resources\ItemCardResource;
use App\Models\Cart;
use App\Services\New\CartService;
use App\Services\New\DigitalProductVariationService;
use App\Services\New\ProductRetailService;
use App\Services\New\ShippingMethodService;
use App\Services\New\ShippingTypeService;
use App\Services\New\ShopService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Builder\app\Contracts\CartProvider as CartProviderContract;
use Modules\Builder\app\Services\StorefrontContext;

class CartProvider implements CartProviderContract
{
    public function __construct(
        private StorefrontContext $context,
        private readonly CartService $cartService,
        private readonly ProductRetailService $productService,
        private readonly ShopService $shopService,
        private readonly ShippingTypeService $shippingTypeService,
        private readonly ShippingMethodService $shippingMethodService,
        private readonly DigitalProductVariationService $digitalProductVariationService,
    ) {}

    public function list(): array
    {
        $rows = $this->ownerRows()->map(fn (Cart $row) => $this->formatRow($row))->values()->all();

        return $this->withTotals($rows);
    }

    public function add(array $payload): array
    {
        $variant = $this->resolveVariant($payload);
        $product = $this->productService->findForCart(id: (int) ($payload['item_id'] ?? 0));

        $result = $product === null
            ? ['status' => CartService::STATUS_FAILED, 'reason' => CartService::REASON_PRODUCT_UNAVAILABLE]
            : $this->addProductToCart(product: $product, data: $this->buildAddData($payload, $variant));

        if (($result['status'] ?? CartService::STATUS_SUCCESS) === CartService::STATUS_FAILED) {
            throw ValidationException::withMessages(['item_id' => isset($result['reason']) ? $this->cartService->reasonMessage(result: $result) : translate('Could not add to cart')]);
        }

        return $this->list();
    }

    public function update(int $cartId, array $payload): array
    {
        $this->ownedRow($cartId);

        $result = $this->updateCartItemQuantity(cartId: $cartId, quantity: max(1, (int) ($payload['quantity'] ?? 1)));

        if (($result['status'] ?? CartService::STATUS_SUCCESS) === CartService::STATUS_FAILED) {
            throw ValidationException::withMessages(['quantity' => isset($result['reason']) ? $this->cartService->reasonMessage(result: $result) : translate('Sorry stock is limited')]);
        }

        return $this->list();
    }

    public function remove(int $cartId): array
    {
        $this->ownedRow($cartId);
        $this->cartService->deleteBy(params: [...$this->ownerFilters(), 'id' => $cartId]);

        return $this->list();
    }

    public function clear(): array
    {
        if ($this->context->getShopperId() !== null) {
            $this->cartService->deleteBy(params: $this->ownerFilters());
        }

        return $this->list();
    }

    public function count(): int
    {
        return $this->context->getShopperId() === null ? 0 : $this->cartService->count(filters: $this->visibleOwnerFilters());
    }

    private function buildAddData(array $payload, ?string $variant): array
    {
        return [
            'id' => (int) ($payload['item_id'] ?? 0),
            'quantity' => max(1, (int) ($payload['quantity'] ?? 1)),
            'buy_now' => 0,
            'shipping_method_exist' => $variant ? 1 : 0,
            'product_variation_code' => $variant,
            'variant_key' => $variant,
            'guest_id' => $this->context->getGuestId(),
        ];
    }

    private function addProductToCart(Model $product, array $data): array
    {
        $shippingType = $this->shippingTypeService->resolveTypeForProduct(product: $product);

        return $this->cartService->addToCart(
            product: $product,
            data: $data,
            customerId: $this->context->getUserId(),
            guestId: $this->legacyGuestId(),
            isShopClosed: $this->shopService->isClosedForAuthor(authorType: $product->added_by, shop: $product->seller?->shop),
            shippingType: $shippingType,
            sellerShippingList: $this->shippingMethodService->getCartShippingOptions(product: $product, shippingType: $shippingType),
            digitalVariation: $this->digitalProductVariationService->findBy(params: [
                'product_id' => $product->id,
                'variant_key' => $data['variant_key'],
            ]),
        );
    }

    private function updateCartItemQuantity(int $cartId, int $quantity): array
    {
        $customerId = $this->context->getUserId();
        $guestId = $this->legacyGuestId();

        $cartItem = $this->cartService->findBy(params: [
            'id' => $cartId,
            'customer_id' => $customerId ?? $guestId,
            'is_guest' => $customerId === null ? CartService::GUEST : CartService::CUSTOMER,
        ]);
        $product = $cartItem === null ? null : $this->productService->find(id: $cartItem->product_id, relations: ['retailDetail']);

        return $this->cartService->updateItemQuantity(
            cartItem: $product === null ? null : $cartItem,
            product: $product,
            quantity: $quantity,
            isBuyNow: false,
            customerId: $customerId,
            guestId: $guestId,
        );
    }

    private function legacyGuestId(): int|string
    {
        return session('guest_id') ?? $this->context->getGuestId() ?? 0;
    }

    private function resolveVariant(array $payload): ?string
    {
        $variation = $payload['variation'] ?? null;
        $variationType = null;
        if (is_array($variation)) {
            $variationType = $variation[0]['type'] ?? $variation['type'] ?? null;
        }

        $candidates = [
            $payload['variant'] ?? null,
            $payload['product_variation_code'] ?? null,
            $variationType,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && $candidate !== '') {
                return str_replace(' ', '', $candidate);
            }
        }

        return null;
    }

    private function ownerFilters(): array
    {
        $filters = [
            'customer_id' => $this->context->getShopperId(),
            'is_guest' => $this->context->shopperIsGuestFlag(),
        ];

        $vendorId = $this->context->getVendorId();
        if ($vendorId) {
            $filters['seller_id'] = $vendorId;
            $filters['seller_is'] = CartService::SELLER_IS_SELLER;
        }

        return $filters;
    }

    private function visibleOwnerFilters(): array
    {
        return [...$this->ownerFilters(), CartService::FILTER_ACTIVE_PRODUCT => true];
    }

    private function ownerRows(): Collection
    {
        if ($this->context->getShopperId() === null) {
            return collect();
        }

        return $this->cartService->getList(dataLimit: 'all', filters: $this->visibleOwnerFilters(), sortBy: CartService::SORT_OLDEST);
    }

    private function ownedRow(int $cartId): Model
    {
        $cart = $this->context->getShopperId() === null
            ? null
            : $this->cartService->findBy(params: [...$this->ownerFilters(), 'id' => $cartId]);

        if (! $cart) {
            throw ValidationException::withMessages(['cart_id' => translate('Product not found in cart') ?: 'Cart item not found']);
        }

        return $cart;
    }

    private function formatRow(Cart $row): array
    {
        $lineTotal = ((float) $row->price - (float) $row->discount) * (int) $row->quantity;

        $product = $row->product;
        $formatted = $product ? ItemCardResource::fromOne($product) : null;

        return [
            'id' => $row->id,
            'item_id' => $row->product_id,
            'item_type' => 'Item',
            'price' => (float) webCurrencyConverterOnlyDigit(amount: $lineTotal),
            'quantity' => (int) $row->quantity,
            'variation' => $this->formatVariation($row),
            'add_on_ids' => [],
            'add_on_qtys' => [],
            'item' => $formatted,
        ];
    }

    private function formatVariation(Cart $row): array
    {
        $label = collect($this->decodeJson($row->variations))
            ->filter(fn ($value) => \filled($value))
            ->implode(', ');

        if ($label === '') {
            $label = \is_string($row->variant) ? \trim($row->variant) : '';
        }

        if ($label === '') {
            return [];
        }

        return [[
            'type' => $label,
            'price' => (float) webCurrencyConverterOnlyDigit(amount: (float) $row->price),
            'stock' => (int) $row->quantity,
        ]];
    }

    private function withTotals(array $rows): array
    {
        $quantity = 0;
        $subtotal = 0.0;
        foreach ($rows as $row) {
            $quantity += (int) $row['quantity'];
            $subtotal += (float) $row['price'];
        }

        return [
            'items' => $rows,
            'totals' => [
                'count' => \count($rows),
                'quantity' => $quantity,
                'subtotal' => round($subtotal, $this->context->getDigitAfterDecimalPoint()),
            ],
        ];
    }

    private function decodeJson($value): array
    {
        if (\is_array($value)) {
            return $value;
        }
        if (\is_string($value) && $value !== '') {
            $decoded = \json_decode($value, true);

            return \is_array($decoded) ? $decoded : [];
        }

        return [];
    }
}

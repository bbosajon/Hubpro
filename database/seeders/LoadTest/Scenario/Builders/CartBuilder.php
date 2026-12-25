<?php

namespace Database\Seeders\LoadTest\Scenario\Builders;

use App\Enums\BusinessModule;
use App\Services\New\CartService;
use App\Services\New\ProductService;

class CartBuilder extends Builder
{
    private const ACTIVE_CART_DAYS = 30;

    private const GUEST_CART_SHARE = 0.15;

    private const GUEST_CART_GROUP_PREFIX = 'guest';

    private const LINES_PER_BATCH = 2000;

    private const VARIANT_SEPARATOR = '-';

    private array $joinTimes = [];

    private array $colorNamesByCode = [];

    private array $tiers = [];

    public function name(): string
    {
        return 'carts';
    }

    public function primaryTable(): string
    {
        return 'carts';
    }

    public function tables(): array
    {
        return ['carts', 'cart_shippings'];
    }

    public function plannedRowCount(): int
    {
        return (int) ($this->volume->count('cart_lines') * 1.3);
    }

    public function build(): void
    {
        $customerIds = $this->registry->customerIds();
        $guestIds = $this->registry->guestIds();
        $pools = [
            BusinessModule::RETAIL => $this->registry->sellableProducts(BusinessModule::RETAIL),
            BusinessModule::WHOLESALE => $this->registry->sellableProducts(BusinessModule::WHOLESALE),
        ];
        $this->joinTimes = $this->registry->customerJoinTimes();
        $this->colorNamesByCode = array_column($this->registry->colors(), 'name', 'code');
        $this->tiers = $this->registry->wholesaleTiersByProduct();
        $remaining = $this->volume->count('cart_lines');
        $carts = [];
        $plannedLines = 0;

        while ($remaining > 0 && $customerIds !== []) {
            $businessModule = $this->random->chance(0.8) ? BusinessModule::RETAIL : BusinessModule::WHOLESALE;

            if ($pools[$businessModule] === []) {
                continue;
            }

            $owner = $this->pickCartOwner(businessModule: $businessModule, customerIds: $customerIds, guestIds: $guestIds);
            $cart = $this->planCart(owner: $owner, businessModule: $businessModule, products: $pools[$businessModule], lineCount: min($this->random->int(1, 5), $remaining));
            $carts[] = $cart;
            $remaining -= count($cart['lines']);
            $plannedLines += count($cart['lines']);

            if ($plannedLines >= self::LINES_PER_BATCH) {
                $this->writeCarts($carts);
                $carts = [];
                $plannedLines = 0;
            }
        }

        $this->writeCarts($carts);
        $this->joinTimes = [];
        $this->tiers = [];
    }

    private function pickCartOwner(string $businessModule, array $customerIds, array $guestIds): array
    {
        if ($businessModule === BusinessModule::RETAIL && $guestIds !== [] && $this->random->chance(self::GUEST_CART_SHARE)) {
            return ['id' => $this->random->pick($guestIds), 'is_guest' => true];
        }

        return ['id' => $this->random->pick($customerIds), 'is_guest' => false];
    }

    private function planCart(array $owner, string $businessModule, array $products, int $lineCount): array
    {
        $lead = $products[$this->random->skewedIndex(count($products), 2.0)];
        $sameOwner = array_values(array_filter(
            $this->random->pickMany($products, 40),
            static fn (array $product): bool => $product['added_by'] === $lead['added_by'] && $product['user_id'] === $lead['user_id'] && $product['id'] !== $lead['id'],
        ));
        $lines = array_merge([$lead], array_slice($sameOwner, 0, $lineCount - 1));
        $earliest = max([...array_column($lines, 'created_at'), $owner['is_guest'] ? 0 : ($this->joinTimes[$owner['id']] ?? 0)]);

        return [
            'owner' => $owner,
            'business_module' => $businessModule,
            'cart_group_id' => ($owner['is_guest'] ? self::GUEST_CART_GROUP_PREFIX : $owner['id']).'-'.$this->random->token(5).'-'.$this->timeline->now(),
            'added_at' => $this->timeline->recentMomentAfter(earliest: $earliest, withinDays: self::ACTIVE_CART_DAYS),
            'lines' => $lines,
        ];
    }

    private function writeCarts(array $carts): void
    {
        if ($carts === []) {
            return;
        }

        $variantProductIds = [];

        foreach ($carts as $cart) {
            foreach ($cart['lines'] as $product) {
                if ($product['variants'] !== []) {
                    $variantProductIds[$product['id']] = $product['id'];
                }
            }
        }

        $variantPrices = $this->registry->variantPricesByProduct(productIds: array_values($variantProductIds));
        $variationOptions = $this->registry->variationOptionsByProduct(productIds: array_values($variantProductIds));

        foreach ($carts as $cart) {
            $this->writeCart(cart: $cart, variantPrices: $variantPrices, variationOptions: $variationOptions);
        }
    }

    private function writeCart(array $cart, array $variantPrices, array $variationOptions): void
    {
        $isWholesale = $cart['business_module'] === BusinessModule::WHOLESALE;

        foreach ($cart['lines'] as $product) {
            $isAdmin = $product['added_by'] === ProductService::ADDED_BY_ADMIN;
            $quantity = $isWholesale ? $product['minimum_order_qty'] * $this->random->int(1, 3) : $this->random->int(1, 2);
            $variant = $product['variants'] === [] ? '' : (string) $this->random->pick($product['variants']);
            $price = $isWholesale ? $this->getTierPrice(product: $product, quantity: $quantity) : ($variantPrices[$product['id']][$variant] ?? $product['unit_price']);
            $selection = $this->getVariantSelection(variant: $variant, options: $variationOptions[$product['id']] ?? ['colors' => [], 'choice_options' => []]);

            $this->writer->add('carts', [
                'business_module' => $cart['business_module'],
                'campaign_id' => null,
                'customer_id' => $cart['owner']['id'],
                'cart_group_id' => $cart['cart_group_id'],
                'product_id' => $product['id'],
                'product_type' => $product['product_type'],
                'digital_product_type' => null,
                'color' => $selection['color'],
                'choices' => $this->json($selection['choices']),
                'variations' => $this->json($selection['variations']),
                'variant' => $variant,
                'quantity' => $quantity,
                'price' => $this->money($price),
                'tax' => $this->money($price * $product['tax'] / 100),
                'discount' => $this->money($product['discount_type'] === 'percent' ? $price * $product['discount'] / 100 : min($product['discount'], $price)),
                'tax_model' => $product['tax_model'],
                'is_checked' => $this->random->chance(0.8) ? 1 : 0,
                'slug' => $product['slug'],
                'name' => $product['name'],
                'thumbnail' => $product['thumbnail'],
                'seller_id' => $isAdmin ? 1 : $product['user_id'],
                'seller_is' => $isAdmin ? CartService::SELLER_IS_ADMIN : CartService::SELLER_IS_SELLER,
                ...$this->timestamps($cart['added_at']),
                'shop_info' => null,
                'shipping_cost' => 0,
                'shipping_type' => 'order_wise',
                'is_guest' => $cart['owner']['is_guest'] ? 1 : 0,
            ]);
        }

        if ($this->random->chance(0.3)) {
            $this->writer->add('cart_shippings', [
                'cart_group_id' => $cart['cart_group_id'],
                'shipping_method_id' => $this->registry->shippingMethodId($cart['business_module']),
                'shipping_cost' => $this->random->int(1, 10),
                ...$this->timestamps($cart['added_at']),
            ]);
        }
    }

    private function getTierPrice(array $product, int $quantity): float
    {
        foreach ($this->tiers[$product['id']] ?? [] as $tier) {
            if ($quantity >= $tier['min_qty'] && $quantity <= $tier['max_qty']) {
                return (float) $tier['unit_price'];
            }
        }

        return $product['unit_price'];
    }

    private function getVariantSelection(string $variant, array $options): array
    {
        $selection = ['color' => null, 'choices' => [], 'variations' => []];

        if ($variant === '') {
            return $selection;
        }

        $parts = explode(self::VARIANT_SEPARATOR, $variant);

        if ($options['colors'] !== []) {
            $colorPart = array_shift($parts);
            $colorCode = $this->findColorCode(colorCodes: $options['colors'], compactName: (string) $colorPart);
            $selection['color'] = $colorCode;
            $selection['variations']['color'] = $colorCode === null ? $colorPart : $this->colorNamesByCode[$colorCode];
        }

        foreach ($options['choice_options'] as $position => $choice) {
            $value = $this->findChoiceOption(options: $choice['options'] ?? [], compactValue: (string) ($parts[$position] ?? ''));
            $selection['choices'][$choice['name']] = $value;
            $selection['variations'][$choice['title']] = $value;
        }

        return $selection;
    }

    private function findColorCode(array $colorCodes, string $compactName): ?string
    {
        foreach ($colorCodes as $code) {
            if (isset($this->colorNamesByCode[$code]) && str_replace(' ', '', $this->colorNamesByCode[$code]) === $compactName) {
                return $code;
            }
        }

        return null;
    }

    private function findChoiceOption(array $options, string $compactValue): ?string
    {
        foreach ($options as $option) {
            if (str_replace(' ', '', (string) $option) === $compactValue) {
                return (string) $option;
            }
        }

        return null;
    }
}

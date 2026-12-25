<?php

namespace App\Services\New\Promotion;

use App\Enums\PromotionType;
use App\Events\OrderLinePromotionsRequestedEvent;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

class PromotionAttributionResolver
{
    private const DISCOUNT_TYPE_PERCENT = 'percent';

    private const DISCOUNT_TYPE_FLAT = 'flat';

    private const PERCENT_ALIASES = ['percent', 'percentage'];

    /**
     * @param  array<int, int|string>  $productIds
     * @return array{deals: array<int, array{type: string, id: int, title: ?string}>, campaigns: array<int, array{id: int, title: ?string}>}
     */
    public function exposureFor(array $productIds, string $businessModule, ?CarbonInterface $at = null): array
    {
        $event = new OrderLinePromotionsRequestedEvent(
            productIds: array_values(array_unique(array_map('intval', $productIds))),
            businessModule: $businessModule,
            at: $at ?? Carbon::now(),
        );

        event($event);

        return ['deals' => $event->deals, 'campaigns' => $event->campaigns];
    }

    /** @return array<string, mixed> */
    public function attributionForLine(int $productId, array|object $product, float $unitPrice, string $businessModule, ?float $discountPerUnit = null): array
    {
        return $this->attributionFor(
            productId: $productId,
            product: $product,
            unitPrice: $unitPrice,
            exposure: $this->exposureFor(productIds: [$productId], businessModule: $businessModule),
            discountPerUnit: $discountPerUnit,
        );
    }

    /**
     * @param  array{deals: array<int, array<string, mixed>>, campaigns: array<int, array<string, mixed>>}  $exposure
     * @return array<string, mixed>
     */
    public function attributionFor(int $productId, array|object $product, float $unitPrice, array $exposure, ?float $discountPerUnit = null): array
    {
        $discountPerUnit ??= (float) getProductPriceByType(product: $product, type: 'discounted_amount', result: 'value', price: $unitPrice);
        $pricePromotion = $this->pricePromotion(product: $product, discountPerUnit: $discountPerUnit, campaign: $exposure['campaigns'][$productId] ?? null);
        $deal = ($pricePromotion['promotion_type'] ?? null) === PromotionType::CLEARANCE ? null : ($exposure['deals'][$productId] ?? null);

        return $pricePromotion + [
            'campaign_id' => null,
            'promotion_type' => null,
            'promotion_id' => null,
            'promotion_title' => null,
            'promotion_discount_type' => null,
            'deal_type' => $deal['type'] ?? null,
            'deal_id' => $deal['id'] ?? null,
            'deal_title' => $deal['title'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    private function pricePromotion(array|object $product, float $discountPerUnit, ?array $campaign): array
    {
        if ($discountPerUnit <= 0) {
            return [];
        }

        $clearance = data_get($product, 'clearanceSale') ?: data_get($product, 'clearance_sale');

        if ($campaign !== null) {
            return [
                'campaign_id' => $campaign['id'],
                'promotion_type' => PromotionType::CAMPAIGN,
                'promotion_id' => $campaign['id'],
                'promotion_title' => $campaign['title'] ?? null,
                'promotion_discount_type' => $this->discountType(data_get($product, 'discount_type')),
            ];
        }

        if ($clearance) {
            return [
                'promotion_type' => PromotionType::CLEARANCE,
                'promotion_id' => data_get($clearance, 'setup_id'),
                'promotion_discount_type' => $this->discountType(data_get($clearance, 'discount_type')),
            ];
        }

        return [
            'promotion_type' => PromotionType::PRODUCT_DISCOUNT,
            'promotion_discount_type' => $this->discountType(data_get($product, 'discount_type')),
        ];
    }

    private function discountType(mixed $type): ?string
    {
        return match (true) {
            in_array($type, self::PERCENT_ALIASES, true) => self::DISCOUNT_TYPE_PERCENT,
            $type === self::DISCOUNT_TYPE_FLAT => self::DISCOUNT_TYPE_FLAT,
            default => null,
        };
    }
}

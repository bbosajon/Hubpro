<?php

namespace Database\Seeders\LoadTest\Scenario\Builders;

use App\Enums\BusinessModule;
use Database\Seeders\LoadTest\Scenario\ImagePool;

class CampaignBuilder extends Builder
{
    private const SHOP_STATUS_WEIGHTS = ['approved' => 75, 'pending' => 15, 'denied' => 10];

    private const CAMPAIGN_TITLES = ['Bulk Buy Festival', 'Factory Direct Week', 'Restock Rush', 'Trade Fair Specials', 'Quarter End Clearance', 'Distributor Days'];

    private const ACTIVE_CAMPAIGN_SHARE = 0.2;

    private const PRODUCTS_PER_SHOP = 10;

    public function name(): string
    {
        return 'campaigns';
    }

    public function primaryTable(): string
    {
        return 'campaigns';
    }

    public function tables(): array
    {
        return ['campaigns', 'campaign_shops', 'campaign_shop_products'];
    }

    public function plannedRowCount(): int
    {
        return $this->volume->count('campaigns') + $this->volume->count('campaign_shops') * (1 + self::PRODUCTS_PER_SHOP);
    }

    public function build(): void
    {
        $productsBySeller = $this->registry->wholesaleCampaignProductsBySeller();
        $sellerIds = array_keys($productsBySeller);

        if ($sellerIds === []) {
            return;
        }

        $campaignCount = $this->volume->count('campaigns');
        $shopsPerCampaign = max(intdiv($this->volume->count('campaign_shops'), $campaignCount), 1);

        for ($index = 0; $index < $campaignCount; $index++) {
            $campaign = $this->buildCampaign($index);

            foreach ($this->random->pickMany($sellerIds, $shopsPerCampaign) as $sellerId) {
                $this->buildCampaignShop(campaign: $campaign, sellerId: $sellerId, productIds: $productsBySeller[$sellerId]);
            }
        }
    }

    private function buildCampaign(int $index): array
    {
        $isActive = $this->random->chance(self::ACTIVE_CAMPAIGN_SHARE);
        $startsAt = $isActive ? $this->timeline->daysAgo($this->random->int(1, 10)) : $this->timeline->moment();
        $endsAt = $startsAt + $this->random->int(7, 45) * 86400;
        $title = $this->random->pick(self::CAMPAIGN_TITLES).' '.($index + 1);
        $id = $this->writer->nextId('campaigns');
        $minimumDiscount = $this->random->int(3, 10);
        $maximumDiscount = $minimumDiscount + $this->random->int(5, 20);

        $this->writer->add('campaigns', [
            'id' => $id,
            'business_module' => BusinessModule::WHOLESALE,
            'title' => $title,
            'slug' => $this->slugify($title, $id),
            'description' => 'Wholesale buyers get extra tier discounts from participating shops.',
            'image' => $this->images->pick(ImagePool::CAMPAIGN),
            'min_discount' => $minimumDiscount,
            'max_discount' => $maximumDiscount,
            'start_date' => $this->stamp($startsAt),
            'end_date' => $this->stamp($endsAt),
            'daily_start_time' => null,
            'daily_end_time' => null,
            'status' => 1,
            ...$this->timestamps($startsAt - 7 * 86400),
        ]);

        return ['id' => $id, 'starts_at' => $startsAt, 'min_discount' => $minimumDiscount, 'max_discount' => $maximumDiscount];
    }

    private function buildCampaignShop(array $campaign, int $sellerId, array $productIds): void
    {
        $status = (string) $this->random->weighted(self::SHOP_STATUS_WEIGHTS);
        $joinedAt = $campaign['starts_at'] - $this->random->int(1, 6) * 86400;
        $campaignShopId = $this->writer->add('campaign_shops', [
            'campaign_id' => $campaign['id'],
            'seller_id' => $sellerId,
            'status' => $status,
            'deny_note' => $status === 'denied' ? 'Discount below the campaign minimum.' : null,
            'is_active' => $status === 'approved' ? 1 : 0,
            'joined_at' => $this->stamp($joinedAt),
            ...$this->timestamps($joinedAt),
        ]);

        foreach ($this->random->pickMany($productIds, self::PRODUCTS_PER_SHOP) as $productId) {
            $this->writer->add('campaign_shop_products', [
                'campaign_shop_id' => $campaignShopId,
                'product_id' => $productId,
                'discount' => $this->random->int($campaign['min_discount'], $campaign['max_discount']),
                ...$this->timestamps($joinedAt),
            ]);
        }
    }
}

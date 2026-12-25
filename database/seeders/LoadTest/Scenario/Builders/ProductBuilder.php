<?php

namespace Database\Seeders\LoadTest\Scenario\Builders;

use App\Enums\BusinessModule;
use App\Services\New\ProductService;
use Database\Seeders\LoadTest\Scenario\ImagePool;
use Database\Seeders\LoadTest\Scenario\Registry;
use Database\Seeders\LoadTest\Scenario\Vocabulary;

class ProductBuilder extends Builder
{
    public const PRODUCT_TYPE = 'App\Models\Product';

    public const TYPE_PHYSICAL = 'physical';

    public const TYPE_DIGITAL = 'digital';

    private const REQUEST_PENDING = 0;

    private const REQUEST_APPROVED = 1;

    private const REQUEST_DENIED = 2;

    private const LIFECYCLE_WEIGHTS = ['active' => 90, 'pending' => 4, 'denied' => 3, 'inactive' => 3];

    private const STOCK_WEIGHTS = ['out' => 8, 'low' => 17, 'normal' => 75];

    private const WHOLESALE_MOQ_OPTIONS = [10 => 20, 20 => 20, 50 => 25, 100 => 20, 200 => 10, 500 => 5];

    private const DIGITAL_STOCK = 999999999;

    private const LAUNCH_CATALOG_SHARE = 0.6;

    private const LAUNCH_WINDOW_DAYS = 60;

    private const TAX_TYPE_PERCENT = 'percent';

    private const TAX_MODEL_EXCLUDE = 'exclude';

    private const ADMIN_PRODUCT_SHARE = 0.25;

    private const MEGA_SELLER_SHARE = 0.2;

    private const WHOLESALE_SELLER_SHARE = 0.3;

    private const ACTIVE_CATALOG_SHARE = 0.85;

    private const VARIANT_SHARE = 0.35;

    private const TRANSLATED_SHARE = 0.4;

    private const SEO_SHARE = 0.6;

    private const FAQ_QUESTIONS = ['Is this product original?', 'What is the warranty period?', 'How long does delivery take?', 'Can I return it if it does not fit?', 'Is cash on delivery available?'];

    private const FAQ_ANSWERS = ['Yes, every unit is sourced from the brand or an authorised distributor.', 'The seller offers a twelve month warranty.', 'Delivery takes two to five working days depending on your city.', 'Yes, unused items can be returned within seven days.', 'Yes, cash on delivery is available in most cities.'];

    private const DIGITAL_FORMATS = ['pdf', 'epub', 'mp3', 'zip'];

    private array $sellerPools = [];

    private array $categoryPools = [];

    private array $brandPools = [];

    private array $tagSampler = [];

    private int $faqsRemaining = 0;

    public function name(): string
    {
        return 'products';
    }

    public function primaryTable(): string
    {
        return 'products';
    }

    public function tables(): array
    {
        return ['products', 'products_retail', 'products_wholesale', 'products_wholesale_attribute_images', 'product_stocks', 'product_seos', 'product_tag', 'product_faqs', 'digital_product_variations', 'digital_product_authors', 'digital_product_publishing_houses', 'translations'];
    }

    public function plannedRowCount(): int
    {
        $products = $this->volume->count('retail_physical_products') + $this->volume->count('retail_digital_products') + $this->volume->count('wholesale_products');

        return (int) ($products * 9.5);
    }

    public function build(): void
    {
        $this->faqsRemaining = $this->volume->count('product_faqs');
        $this->tagSampler = ['ids' => $this->registry->tagIds(), 'zipf' => $this->random->zipf(max(count($this->registry->tagIds()), 1), 1.1)];

        $this->buildProducts(businessModule: BusinessModule::RETAIL, productType: self::TYPE_PHYSICAL, count: $this->volume->count('retail_physical_products'));
        $this->buildProducts(businessModule: BusinessModule::RETAIL, productType: self::TYPE_DIGITAL, count: $this->volume->count('retail_digital_products'));
        $this->buildProducts(businessModule: BusinessModule::WHOLESALE, productType: self::TYPE_PHYSICAL, count: $this->volume->count('wholesale_products'));
    }

    private function buildProducts(string $businessModule, string $productType, int $count): void
    {
        for ($index = 0; $index < $count; $index++) {
            $owner = $this->pickOwner($businessModule);
            $placement = $this->pickPlacement(businessModule: $businessModule, productType: $productType);
            $this->buildProduct(businessModule: $businessModule, productType: $productType, owner: $owner, placement: $placement);
        }
    }

    private function buildProduct(string $businessModule, string $productType, array $owner, array $placement): void
    {
        $id = $this->writer->nextId('products');
        $department = $placement['department'];
        $noun = $this->random->pick(Vocabulary::nounsOf($department));
        $adjective = $this->random->pick(array_keys(Vocabulary::ADJECTIVES));
        $model = $this->random->pick(['X', 'S', 'Pro ', 'Max ', 'Lite ', '']).$this->random->int(1, 999);
        $name = trim(($placement['brand_name'] ?? '').' '.$adjective.' '.$noun.' '.$model);
        $createdAt = $this->getListedAt($owner['created_at']);
        $variation = $this->buildVariation(businessModule: $businessModule, productType: $productType, productCode: strtoupper(substr($noun, 0, 3)).$id);
        $pricing = $this->buildPricing(businessModule: $businessModule, department: $department, variation: $variation);
        $lifecycle = $owner['added_by'] === ProductService::ADDED_BY_ADMIN ? 'active' : (string) $this->random->weighted(self::LIFECYCLE_WEIGHTS);
        $images = $this->images->pickMany(ImagePool::PRODUCT, $this->random->int(3, 6));

        $this->writer->add('products', [
            'id' => $id,
            'business_module' => $businessModule,
            'added_by' => $owner['added_by'],
            'user_id' => $owner['user_id'],
            'shop_id' => $owner['shop_id'],
            'name' => $name,
            'slug' => $this->slugify($name, $id),
            'product_type' => $productType,
            'category_ids' => $this->json($placement['category_ids']),
            'category_id' => $placement['root_id'],
            'sub_category_id' => $placement['sub_id'],
            'sub_sub_category_id' => $placement['leaf_id'],
            'brand_id' => $placement['brand_id'],
            'unit' => $this->random->pick(Vocabulary::DEPARTMENTS[$department]['units']),
            'min_qty' => 1,
            'refundable' => $this->random->chance(0.85) ? 1 : 0,
            'images' => $this->json($this->imageEntries($images)),
            'thumbnail' => $this->images->pick(ImagePool::PRODUCT_THUMBNAIL),
            'thumbnail_storage_type' => self::STORAGE_PUBLIC,
            'video_provider' => 'youtube',
            'video_url' => $this->random->chance(0.1) ? 'https://www.youtube.com/embed/loadtest'.$id : null,
            'colors' => $this->json($variation['color_codes']),
            'variant_product' => $variation['rows'] === [] ? 0 : 1,
            'attributes' => $this->json($variation['attribute_ids']),
            'choice_options' => $this->json($variation['choice_options']),
            'published' => $lifecycle === 'active' ? 1 : 0,
            'unit_price' => $pricing['unit_price'],
            'discounted_unit_price' => $pricing['discounted_unit_price'],
            'tax' => 0,
            'tax_type' => self::TAX_TYPE_PERCENT,
            'tax_model' => self::TAX_MODEL_EXCLUDE,
            'discount' => $pricing['discount'],
            'discount_type' => $pricing['discount_type'],
            'current_stock' => $productType === self::TYPE_DIGITAL ? self::DIGITAL_STOCK : $variation['total_stock'],
            'rating_avg' => 0,
            'rating_count' => 0,
            'order_count' => 0,
            'wishlist_count' => 0,
            'minimum_order_qty' => $pricing['minimum_order_qty'],
            'details' => $this->describe(name: $name),
            'free_shipping' => $this->random->chance(0.1) ? 1 : 0,
            'attachment' => null,
            ...$this->timestamps($createdAt, $this->timeline->between($createdAt, $this->timeline->now())),
            'status' => in_array($lifecycle, ['active'], true) ? 1 : 0,
            'featured_status' => 1,
            'meta_title' => $name,
            'meta_description' => 'Buy '.$name.' online at the best price.',
            'meta_image' => $images[0],
            'request_status' => match ($lifecycle) {
                'pending' => self::REQUEST_PENDING,
                'denied' => self::REQUEST_DENIED,
                default => self::REQUEST_APPROVED,
            },
            'denied_note' => $lifecycle === 'denied' ? 'Images do not meet the listing guidelines.' : null,
            'shipping_cost' => $this->random->chance(0.6) ? $this->random->int(1, 10) : 0,
            'multiply_qty' => $this->random->chance(0.3) ? 1 : 0,
            'code' => strtoupper($this->random->token(4)).$id,
        ]);

        $this->buildModuleSatellite(productId: $id, businessModule: $businessModule, productType: $productType, variation: $variation, pricing: $pricing, images: $images, createdAt: $createdAt);
        $this->buildStocks(productId: $id, variation: $variation, createdAt: $createdAt);
        $this->buildDescriptors(productId: $id, name: $name, department: $department, noun: $noun, adjective: $adjective, model: $model, image: $images[0], createdAt: $createdAt);

        if ($productType === self::TYPE_DIGITAL) {
            $this->buildDigitalExtras(productId: $id, createdAt: $createdAt);
        }
    }

    private function getListedAt(int $ownerJoinedAt): int
    {
        if ($this->random->chance(self::LAUNCH_CATALOG_SHARE)) {
            return $this->timeline->between($ownerJoinedAt, min($ownerJoinedAt + self::LAUNCH_WINDOW_DAYS * 86400, $this->timeline->now()));
        }

        return $this->timeline->momentAfter($ownerJoinedAt);
    }

    private function pickOwner(string $businessModule): array
    {
        $pool = $this->sellerPool($businessModule);

        if (($pool['mega'] === [] && $pool['sellers'] === []) || $this->random->chance(self::ADMIN_PRODUCT_SHARE)) {
            return ['added_by' => ProductService::ADDED_BY_ADMIN, 'user_id' => Registry::ADMIN_SELLER_ID, 'shop_id' => $this->registry->adminShopId(), 'created_at' => $this->timeline->startOfHistory()];
        }

        $megaSellers = $pool['mega'];
        $seller = $megaSellers !== [] && ($pool['sellers'] === [] || $this->random->chance(self::MEGA_SELLER_SHARE))
            ? $this->random->pick($megaSellers)
            : $pool['sellers'][$pool['zipf']->sample()];

        return ['added_by' => ProductService::ADDED_BY_SELLER, 'user_id' => $seller['id'], 'shop_id' => $seller['shop_id'], 'created_at' => $seller['created_at']];
    }

    private function sellerPool(string $businessModule): array
    {
        if (isset($this->sellerPools[$businessModule])) {
            return $this->sellerPools[$businessModule];
        }

        $sellers = $this->registry->approvedSellers();
        $megaCount = $this->volume->count('mega_sellers');
        $mega = array_slice($sellers, 0, $megaCount);
        $regular = array_slice($sellers, $megaCount);

        if ($businessModule === BusinessModule::WHOLESALE) {
            $regular = array_values(array_filter($regular, static fn (array $seller): bool => self::WHOLESALE_SELLER_SHARE * 10 > $seller['id'] % 10));
        }

        return $this->sellerPools[$businessModule] = ['mega' => $mega, 'sellers' => $regular, 'zipf' => $this->random->zipf(max(count($regular), 1), 0.9)];
    }

    private function pickPlacement(string $businessModule, string $productType): array
    {
        $pool = $this->categoryPool(businessModule: $businessModule, productType: $productType);
        $entry = $pool['leaves'][$pool['zipf']->sample()];
        $brands = $this->brandPool($businessModule);
        $brandId = $productType === self::TYPE_DIGITAL ? null : $brands['ids'][$brands['zipf']->sample()];

        return [
            'department' => $entry['department'],
            'root_id' => (int) $entry['root']['id'],
            'sub_id' => (int) $entry['sub']['id'],
            'leaf_id' => (int) $entry['leaf']['id'],
            'category_ids' => [
                ['id' => (string) $entry['root']['id'], 'position' => 1],
                ['id' => (string) $entry['sub']['id'], 'position' => 2],
                ['id' => (string) $entry['leaf']['id'], 'position' => 3],
            ],
            'brand_id' => $brandId,
            'brand_name' => $brandId === null ? null : $brands['names'][$brandId],
        ];
    }

    private function categoryPool(string $businessModule, string $productType): array
    {
        $key = $businessModule.$productType;

        if (isset($this->categoryPools[$key])) {
            return $this->categoryPools[$key];
        }

        $leaves = [];

        foreach ($this->registry->categoryLeaves($businessModule) as $entry) {
            $entry['department'] = $this->departmentOf($entry['root']['name']);
            $isDigitalDepartment = $entry['department'] === Vocabulary::DIGITAL_DEPARTMENT;

            if ($isDigitalDepartment === ($productType === self::TYPE_DIGITAL)) {
                $leaves[] = $entry;
            }
        }

        shuffle($leaves);
        $leaves = array_slice($leaves, 0, max((int) round(count($leaves) * self::ACTIVE_CATALOG_SHARE), 1));

        return $this->categoryPools[$key] = ['leaves' => $leaves, 'zipf' => $this->random->zipf(count($leaves), 0.8)];
    }

    private function brandPool(string $businessModule): array
    {
        if (isset($this->brandPools[$businessModule])) {
            return $this->brandPools[$businessModule];
        }

        $names = $this->registry->brandNames($businessModule);
        $ids = array_keys($names);
        shuffle($ids);
        $ids = array_slice($ids, 0, max((int) round(count($ids) * self::ACTIVE_CATALOG_SHARE), 1));

        return $this->brandPools[$businessModule] = ['ids' => $ids, 'names' => $names, 'zipf' => $this->random->zipf(count($ids), 1.05)];
    }

    private function departmentOf(string $rootName): string
    {
        foreach (Vocabulary::departmentNames() as $department) {
            if (str_contains($rootName, $department)) {
                return $department;
            }
        }

        return Vocabulary::departmentNames()[0];
    }

    private function buildVariation(string $businessModule, string $productType, string $productCode): array
    {
        $variation = ['rows' => [], 'color_codes' => [], 'attribute_ids' => [], 'choice_options' => [], 'color_names' => [], 'total_stock' => $this->stockLevel($businessModule)];

        if ($productType === self::TYPE_DIGITAL || $this->registry->colors() === [] || $this->registry->attributes($businessModule) === [] || ! $this->random->chance(self::VARIANT_SHARE)) {
            return $variation;
        }

        $colors = $this->random->pickMany($this->registry->colors(), $this->random->int(1, 3));
        $attribute = $this->random->pick($this->registry->attributes($businessModule));
        $options = $this->random->pickMany(CatalogBuilder::ATTRIBUTE_OPTIONS[$attribute['name']], $this->random->int(2, 3));
        $totalStock = 0;

        foreach ($colors as $color) {
            foreach ($options as $option) {
                $quantity = $this->stockLevel($businessModule);
                $totalStock += $quantity;
                $type = str_replace(' ', '', (string) $color['name']).'-'.str_replace(' ', '', $option);
                $variation['rows'][] = ['type' => $type, 'price' => 0, 'sku' => $productCode.'-'.$type, 'qty' => $quantity];
            }
        }

        $variation['color_codes'] = array_column($colors, 'code');
        $variation['color_names'] = array_column($colors, 'name');
        $variation['attribute_ids'] = [(string) $attribute['id']];
        $variation['choice_options'] = [['name' => 'choice_'.$attribute['id'], 'title' => $attribute['name'], 'options' => $options]];
        $variation['total_stock'] = $totalStock;

        return $variation;
    }

    private function stockLevel(string $businessModule): int
    {
        $isWholesale = $businessModule === BusinessModule::WHOLESALE;

        return match ($this->random->weighted(self::STOCK_WEIGHTS)) {
            'out' => 0,
            'low' => $this->random->int(1, $isWholesale ? 99 : 9),
            default => $isWholesale ? $this->random->int(500, 20000) : $this->random->int(10, 2000),
        };
    }

    private function buildPricing(string $businessModule, string $department, array &$variation): array
    {
        [$minimum, $maximum] = Vocabulary::DEPARTMENTS[$department]['price'];
        $unitPrice = $this->money($minimum * (($maximum / $minimum) ** ($this->random->unit() ** 1.5)));
        $isWholesale = $businessModule === BusinessModule::WHOLESALE;

        if ($isWholesale) {
            $unitPrice = $this->money(max($unitPrice * 0.6, 0.5));
        }

        $hasDiscount = $this->random->chance(0.35);
        $discountType = $hasDiscount && $this->random->chance(0.7) ? 'percent' : 'flat';
        $discount = match (true) {
            ! $hasDiscount => 0.0,
            $discountType === 'percent' => (float) $this->random->int(5, 40),
            default => $this->money($unitPrice * $this->random->float(0.05, 0.3)),
        };
        $discountedUnitPrice = $discountType === 'percent' ? $unitPrice * (1 - $discount / 100) : $unitPrice - $discount;

        foreach ($variation['rows'] as &$row) {
            $row['price'] = $this->money($unitPrice * $this->random->float(0.95, 1.25));
        }

        unset($row);

        return [
            'unit_price' => $unitPrice,
            'discounted_unit_price' => $this->money($discountedUnitPrice),
            'discount' => $discount,
            'discount_type' => $hasDiscount ? $discountType : 'flat',
            'minimum_order_qty' => $isWholesale ? (int) $this->random->weighted(self::WHOLESALE_MOQ_OPTIONS) : 1,
            'purchase_price' => $this->money($unitPrice * $this->random->float(0.55, 0.8)),
        ];
    }

    private function buildModuleSatellite(int $productId, string $businessModule, string $productType, array $variation, array $pricing, array $images, int $createdAt): void
    {
        if ($businessModule === BusinessModule::WHOLESALE) {
            $this->buildWholesaleSatellite(productId: $productId, variation: $variation, pricing: $pricing, createdAt: $createdAt);
            $this->buildWholesaleAttributeImages(productId: $productId, variation: $variation, images: $images, createdAt: $createdAt);

            return;
        }

        $isDigital = $productType === self::TYPE_DIGITAL;
        $colorImages = array_map(fn (string $code): array => ['image_name' => $this->random->pick($images), 'storage' => self::STORAGE_PUBLIC, 'color' => ltrim($code, '#')], $variation['color_codes']);
        $format = $this->random->pick(self::DIGITAL_FORMATS);

        $this->writer->add('products_retail', [
            'product_id' => $productId,
            'digital_product_type' => $isDigital ? $this->random->pick(['ready_product', 'ready_after_sell']) : null,
            'digital_file_ready' => $isDigital ? 'loadtest-'.$productId.'.'.$format : null,
            'digital_file_ready_storage_type' => self::STORAGE_PUBLIC,
            'digital_product_file_types' => $isDigital ? $this->json([$format]) : null,
            'digital_product_extensions' => $isDigital ? $this->json([$format => [$format]]) : null,
            'featured' => $this->random->chance(0.05) ? '1' : null,
            'flash_deal' => null,
            'color_image' => $this->json($colorImages),
            'variation' => $this->json($variation['rows']),
            'purchase_price' => $pricing['purchase_price'],
            ...$this->timestamps($createdAt),
        ]);
    }

    private function buildWholesaleSatellite(int $productId, array $variation, array $pricing, int $createdAt): void
    {
        $isVariationBased = $variation['rows'] !== [] && $this->random->chance(0.3);
        $isQuantityBased = ! $isVariationBased || $this->random->chance(0.5);
        $hasPriceDrop = $this->random->chance(0.1);
        $hasMoqReduction = $this->random->chance(0.05);
        $rows = [];

        foreach ($isVariationBased ? $variation['color_names'] : [null] as $variationValue) {
            $rows[] = [
                'tiers' => $isQuantityBased ? $this->priceTiers(unitPrice: $pricing['unit_price'], minimumOrderQuantity: $pricing['minimum_order_qty']) : [],
                'discount' => null,
                'unit_price' => $isQuantityBased ? null : $pricing['unit_price'],
                'variation_value' => $variationValue,
            ];
        }

        $this->writer->add('products_wholesale', [
            'product_id' => $productId,
            'reorder_level' => $this->random->int(50, 500),
            'featured' => $this->random->chance(0.05) ? 1 : 0,
            'campaign_eligible' => $this->random->chance(0.4) ? 1 : 0,
            'discount_percentage' => $pricing['discount_type'] === 'percent' ? $pricing['discount'] : 0,
            'previous_min_price' => $hasPriceDrop ? $this->money($pricing['unit_price'] * 1.15) : null,
            'previous_max_price' => $hasPriceDrop ? $this->money($pricing['unit_price'] * 1.3) : null,
            'price_dropped_at' => $hasPriceDrop ? $this->stamp($this->timeline->daysAgo($this->random->int(0, 20))) : null,
            'previous_minimum_order_qty' => $hasMoqReduction ? $pricing['minimum_order_qty'] * 2 : null,
            'moq_reduced_at' => $hasMoqReduction ? $this->stamp($this->timeline->daysAgo($this->random->int(0, 20))) : null,
            'variation_based_price' => $isVariationBased ? 1 : 0,
            'quantity_based_price' => $isQuantityBased ? 1 : 0,
            'variation_type' => $isVariationBased ? 'color' : null,
            'price_setup' => $this->json(['rows' => $rows]),
            ...$this->timestamps($createdAt),
        ]);
    }

    private function buildWholesaleAttributeImages(int $productId, array $variation, array $images, int $createdAt): void
    {
        foreach ($variation['color_names'] as $colorName) {
            foreach ($this->random->pickMany($images, $this->random->int(1, 2)) as $position => $image) {
                $this->writer->add('products_wholesale_attribute_images', [
                    'product_id' => $productId,
                    'attribute_type' => 'color',
                    'attribute_id' => null,
                    'attribute_value' => $colorName,
                    'image' => $image,
                    'storage_type' => self::STORAGE_PUBLIC,
                    'mark_as_additional_image' => 0,
                    'position' => $position,
                    ...$this->timestamps($createdAt),
                ]);
            }
        }
    }

    private function priceTiers(float $unitPrice, int $minimumOrderQuantity): array
    {
        $tiers = [];
        $tierCount = $this->random->int(2, 5);
        $minimumQuantity = $minimumOrderQuantity;
        $price = $unitPrice;

        for ($tier = 0; $tier < $tierCount; $tier++) {
            $maximumQuantity = $tier === $tierCount - 1 ? $minimumQuantity * 10 : $minimumQuantity * $this->random->int(2, 4) - 1;
            $tiers[] = ['max_qty' => $maximumQuantity, 'min_qty' => $minimumQuantity, 'discount' => 0, 'unit_price' => $this->money($price)];
            $minimumQuantity = $maximumQuantity + 1;
            $price = max($price * $this->random->float(0.82, 0.95), 0.1);
        }

        return $tiers;
    }

    private function buildStocks(int $productId, array $variation, int $createdAt): void
    {
        foreach ($variation['rows'] as $row) {
            $this->writer->add('product_stocks', [
                'product_id' => $productId,
                'variant' => $row['type'],
                'sku' => $row['sku'],
                'price' => $row['price'],
                'qty' => $row['qty'],
                ...$this->timestamps($createdAt),
            ]);
        }
    }

    private function buildDescriptors(int $productId, string $name, string $department, string $noun, string $adjective, string $model, string $image, int $createdAt): void
    {
        if ($this->random->chance(self::SEO_SHARE)) {
            $this->writer->add('product_seos', [
                'product_id' => $productId,
                'title' => $name,
                'description' => 'Shop '.$name.' with fast delivery and easy returns.',
                'index' => $this->random->chance(0.95) ? '' : 'noindex',
                'no_follow' => '',
                'no_image_index' => '',
                'no_archive' => '',
                'no_snippet' => '0',
                'max_snippet' => '0',
                'max_snippet_value' => '-1',
                'max_video_preview' => '0',
                'max_video_preview_value' => '-1',
                'max_image_preview' => '0',
                'max_image_preview_value' => 'large',
                'image' => $image,
                ...$this->timestamps($createdAt),
            ]);
        }

        $tagIds = [];

        for ($tag = 0, $tagCount = $this->random->int(0, 2); $tag < $tagCount && $this->tagSampler['ids'] !== []; $tag++) {
            $tagIds[$this->tagSampler['ids'][$this->tagSampler['zipf']->sample()]] = true;
        }

        foreach (array_keys($tagIds) as $tagId) {
            $this->writer->add('product_tag', ['product_id' => $productId, 'tag_id' => $tagId, ...$this->timestamps($createdAt)]);
        }

        if ($this->faqsRemaining > 0 && $this->random->chance(0.12)) {
            $this->buildFaqs(productId: $productId, createdAt: $createdAt);
        }

        if ($this->random->chance(self::TRANSLATED_SHARE)) {
            $this->buildProductTranslations(productId: $productId, department: $department, noun: $noun, adjective: $adjective, model: $model);
        }
    }

    private function buildFaqs(int $productId, int $createdAt): void
    {
        foreach ($this->random->pickMany(array_keys(self::FAQ_QUESTIONS), $this->random->int(1, 3)) as $priority => $faqIndex) {
            $this->writer->add('product_faqs', [
                'product_id' => $productId,
                'question' => self::FAQ_QUESTIONS[$faqIndex],
                'answer' => self::FAQ_ANSWERS[$faqIndex],
                'priority' => $priority + 1,
                'status' => 1,
                ...$this->timestamps($createdAt),
            ]);
            $this->faqsRemaining--;
        }
    }

    private function buildProductTranslations(int $productId, string $department, string $noun, string $adjective, string $model): void
    {
        foreach (Vocabulary::LOCALES as $locale) {
            $localName = Vocabulary::translateAdjective($adjective, $locale).' '.Vocabulary::translateNoun($department, $noun, $locale).' '.$model;

            foreach (['name' => $localName, 'description' => '<p>'.$localName.'</p><p>'.Vocabulary::translateDepartment($department, $locale).'</p>'] as $key => $value) {
                $this->writer->add('translations', [
                    'translationable_type' => self::PRODUCT_TYPE,
                    'translationable_id' => $productId,
                    'locale' => $locale,
                    'key' => $key,
                    'value' => $value,
                ]);
            }
        }
    }

    private function buildDigitalExtras(int $productId, int $createdAt): void
    {
        foreach ($this->random->pickMany(self::DIGITAL_FORMATS, $this->random->int(0, 3)) as $format) {
            $this->writer->add('digital_product_variations', [
                'product_id' => $productId,
                'variant_key' => $format,
                'sku' => 'DG'.$productId.'-'.$format,
                'price' => $this->random->int(2, 60),
                'file' => 'loadtest-'.$productId.'.'.$format,
                ...$this->timestamps($createdAt),
            ]);
        }

        $authorIds = $this->registry->authorIds();
        $publisherIds = $this->registry->publishingHouseIds();

        foreach ($this->random->pickMany($authorIds, $this->random->int(1, 2)) as $authorId) {
            $this->writer->add('digital_product_authors', ['author_id' => $authorId, 'product_id' => $productId, ...$this->timestamps($createdAt)]);
        }

        if ($publisherIds !== []) {
            $this->writer->add('digital_product_publishing_houses', ['publishing_house_id' => $this->random->pick($publisherIds), 'product_id' => $productId, ...$this->timestamps($createdAt)]);
        }
    }

    private function describe(string $name): string
    {
        $features = $this->random->pickMany(Vocabulary::FEATURE_PHRASES, 3);

        return '<p>'.$name.'</p><ul><li>'.implode('</li><li>', $features).'</li></ul>';
    }
}

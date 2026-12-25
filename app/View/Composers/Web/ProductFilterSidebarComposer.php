<?php

namespace App\View\Composers\Web;

use App\Enums\StorefrontFilterOption;
use App\Http\Requests\Customer\Product\FilterOptionRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Fluent;
use Illuminate\View\View;

class ProductFilterSidebarComposer
{
    public const DATA_OPTIONS_URL = 'filterOptionsUrl';

    public const DATA_LINK_CONTEXT = 'filterLinkContext';

    public const DATA_LINK_MODE = 'filterLinkMode';

    public const DATA_BRAND_TOTAL = 'activeBrandsTotal';

    public const DATA_AUTHOR_TOTAL = 'digitalProductAuthorsTotal';

    public const DATA_PUBLISHING_HOUSE_TOTAL = 'publishingHousesTotal';

    private const DATA_FROM_SHOP = 'shop-view';

    private const DATA_FROM_FLASH_DEALS = 'flash-deals';

    private const OPTION_SOURCES = [
        StorefrontFilterOption::BRANDS => [
            'rows' => 'productBrands',
            'total' => self::DATA_BRAND_TOTAL,
            'key' => 'brand_id',
            'array_key' => 'brand_ids',
        ],
        StorefrontFilterOption::AUTHORS => [
            'rows' => 'productAuthors',
            'total' => self::DATA_AUTHOR_TOTAL,
            'key' => 'author_id',
            'array_key' => 'author_ids',
        ],
        StorefrontFilterOption::PUBLISHING_HOUSES => [
            'rows' => 'productPublishingHouses',
            'total' => self::DATA_PUBLISHING_HOUSE_TOTAL,
            'key' => 'publishing_house_id',
            'array_key' => 'publishing_house_ids',
        ],
    ];

    public function composeCategories(View $view): void
    {
        $data = $view->getData();
        $context = $this->getLinkContext(data: $data);

        $view->with([
            'productCategories' => $this->decorateCategories(nodes: $this->toCollection($data['productCategories'] ?? null), depth: 0, context: $context),
            self::DATA_LINK_CONTEXT => $context,
            'categoryChildrenUrl' => $this->getOptionsUrl(data: $data, type: StorefrontFilterOption::CATEGORIES, context: $context),
        ]);
    }

    public function composeCategoryChildren(View $view): void
    {
        $data = $view->getData();
        $context = $this->getLinkContext(data: $data);

        $view->with([
            'categoryNodes' => $this->decorateCategories(nodes: $this->toCollection($data['categoryNodes'] ?? null), depth: (int) ($data['categoryDepth'] ?? 1), context: $context),
            self::DATA_LINK_CONTEXT => $context,
        ]);
    }

    public function composeBrands(View $view): void
    {
        $this->composeOptions(view: $view, type: StorefrontFilterOption::BRANDS);
    }

    public function composeAuthors(View $view): void
    {
        $this->composeOptions(view: $view, type: StorefrontFilterOption::AUTHORS);
    }

    public function composePublishingHouses(View $view): void
    {
        $this->composeOptions(view: $view, type: StorefrontFilterOption::PUBLISHING_HOUSES);
    }

    public function composeOptionItems(View $view): void
    {
        $data = $view->getData();
        $type = (string) ($data['optionType'] ?? StorefrontFilterOption::BRANDS);
        $context = $this->getLinkContext(data: $data);

        $view->with([
            'optionRows' => $this->toCollection($data['optionRows'] ?? null)
                ->map(fn ($row): Fluent => $this->decorateOption(row: $row, type: $type, context: $context))
                ->values(),
            self::DATA_LINK_CONTEXT => $context,
        ]);
    }

    private function composeOptions(View $view, string $type): void
    {
        $data = $view->getData();
        $source = self::OPTION_SOURCES[$type];
        $rows = $this->toCollection($data[$source['rows']] ?? null)->values();
        $context = $this->getLinkContext(data: $data);
        $total = (int) ($source['total'] !== null && isset($data[$source['total']]) ? $data[$source['total']] : $rows->count());

        $view->with([
            'optionType' => $type,
            'optionRows' => $this->getVisibleOptions(rows: $rows, selectedIds: $this->getSelectedOptionIds(type: $type)),
            'optionTotal' => $total,
            'optionHasMore' => $total > StorefrontFilterOption::PAGE_SIZE,
            'optionNextOffset' => StorefrontFilterOption::PAGE_SIZE,
            'optionMoreUrl' => $this->getOptionsUrl(data: $data, type: $type, context: $context),
            self::DATA_LINK_CONTEXT => $context,
        ]);
    }

    private function getVisibleOptions(Collection $rows, array $selectedIds): Collection
    {
        $selectedBeyondFirstPage = $selectedIds === []
            ? new Collection
            : $rows->slice(StorefrontFilterOption::PAGE_SIZE)->filter(fn ($row): bool => in_array((string) $row['id'], $selectedIds, true));

        return $rows->take(StorefrontFilterOption::PAGE_SIZE)->concat($selectedBeyondFirstPage)->values();
    }

    /** @return array<int, string> */
    private function getSelectedOptionIds(string $type): array
    {
        $source = self::OPTION_SOURCES[$type];
        $values = [request($source['key']), ...array_values((array) (request($source['array_key']) ?? []))];

        return array_values(array_map('strval', array_filter($values, static fn ($value): bool => is_scalar($value) && $value !== '')));
    }

    private function decorateOption(mixed $row, string $type, array $context): Fluent
    {
        $source = self::OPTION_SOURCES[$type];
        $selectedValue = request($source['key']);
        $id = $row['id'];

        return new Fluent([
            'id' => $id,
            'name' => $row['name'],
            'count' => $row[StorefrontFilterOption::OPTION_COUNT_KEYS[$type]] ?? 0,
            'link' => $this->getOptionLink(row: $row, type: $type, context: $context),
            'is_padded' => $type !== StorefrontFilterOption::BRANDS,
            'is_active' => $selectedValue !== null && $selectedValue !== '' && $selectedValue == $id,
            'is_checked' => in_array((string) $id, $this->getSelectedOptionIds(type: $type), true),
        ]);
    }

    private function getOptionLink(mixed $row, string $type, array $context): string
    {
        $key = self::OPTION_SOURCES[$type]['key'];
        $offerType = $context['offer_type'];

        if ($type === StorefrontFilterOption::BRANDS) {
            return match ($context['mode']) {
                StorefrontFilterOption::LINK_SHOP => route('vendor-shop', ['slug' => $context['shop_slug'], $key => $row['id'], 'data_from' => 'brand', 'offer_type' => $offerType, 'page' => 1]),
                StorefrontFilterOption::LINK_FLASH_DEALS => route('flash-deals', ['id' => $context['flash_deal_id'], $key => $row['id'], 'data_from' => 'brand', 'offer_type' => $offerType, 'page' => 1]),
                default => route('brand-products', ['slug' => $row['slug'] ?? '', 'offer_type' => $offerType, 'page' => 1]),
            };
        }

        return match ($context['mode']) {
            StorefrontFilterOption::LINK_SHOP => route('vendor-shop', ['slug' => $context['shop_slug'], $key => $row['id'], 'product_type' => 'digital', 'offer_type' => $offerType, 'page' => 1]),
            StorefrontFilterOption::LINK_FLASH_DEALS => route('flash-deals', ['id' => $context['flash_deal_id'], $key => $row['id'], 'product_type' => 'digital', 'offer_type' => $offerType, 'page' => 1]),
            StorefrontFilterOption::LINK_VENDORS => route('vendors', [$key => $row['id'], 'product_type' => 'digital', 'offer_type' => $offerType, 'page' => 1, ...$context['category_params']]),
            default => route('products', [$key => $row['id'], 'product_type' => 'digital', 'offer_type' => $offerType, 'page' => 1]),
        };
    }

    private function decorateCategories(Collection $nodes, int $depth, array $context): Collection
    {
        return $nodes->map(function ($node) use ($depth, $context): Fluent {
            $children = $this->toCollection($node['childes'] ?? null);
            $levelKey = StorefrontFilterOption::LEVEL_KEYS[$depth] ?? null;

            return new Fluent([
                ...($node instanceof Fluent ? $node->getAttributes() : (array) $node),
                'depth' => $depth,
                'count' => $node[StorefrontFilterOption::LEVEL_COUNT_KEYS[$depth] ?? ''] ?? 0,
                'has_children' => (int) ($node['child_count'] ?? $children->count()) > 0,
                'is_children_loaded' => $children->isNotEmpty(),
                'link' => $this->getCategoryLink(node: $node, depth: $depth, context: $context),
                'is_active' => $levelKey !== null && request($levelKey) == $node['id'],
                'is_open' => $this->hasLinkedDescendant(nodes: $children, depth: $depth + 1),
                'is_checked' => $this->isCategoryChecked(node: $node, depth: $depth),
            ]);
        })->values();
    }

    private function getCategoryLink(mixed $node, int $depth, array $context): string
    {
        $levelKey = StorefrontFilterOption::LEVEL_KEYS[$depth] ?? StorefrontFilterOption::LEVEL_KEYS[0];
        $offerType = $context['offer_type'];

        return match ($context['mode']) {
            StorefrontFilterOption::LINK_SHOP => route('vendor-shop', ['slug' => $context['shop_slug'], $levelKey => $node['id'], 'data_from' => 'category', 'offer_type' => $offerType, 'page' => 1]),
            StorefrontFilterOption::LINK_FLASH_DEALS => route('flash-deals', ['id' => $context['flash_deal_id'], $levelKey => $node['id'], 'data_from' => 'category', 'offer_type' => $offerType, 'page' => 1]),
            StorefrontFilterOption::LINK_VENDORS => route('vendors', [$levelKey => $node['id'], 'data_from' => 'category', 'offer_type' => $offerType, 'page' => 1]),
            default => route('category-products', ['slug' => $node['slug'], 'offer_type' => $offerType]),
        };
    }

    private function hasLinkedDescendant(Collection $nodes, int $depth): bool
    {
        $levelKey = StorefrontFilterOption::LEVEL_KEYS[$depth] ?? null;

        if ($levelKey === null) {
            return false;
        }

        $selectedId = request($levelKey);

        return $nodes->contains(fn ($node): bool => in_array($selectedId, [$node['id']])
            || $this->hasLinkedDescendant(nodes: $this->toCollection($node['childes'] ?? null), depth: $depth + 1));
    }

    private function isCategoryChecked(mixed $node, int $depth): bool
    {
        $levelKey = StorefrontFilterOption::LEVEL_KEYS[$depth] ?? null;

        if ($levelKey === null) {
            return false;
        }

        $levelArrayKey = StorefrontFilterOption::LEVEL_ARRAY_KEYS[$depth];

        if (in_array($node['id'], (array) (request($levelArrayKey) ?? [])) || $node['id'] == request($levelKey)) {
            return true;
        }

        return $this->toCollection($node['childes'] ?? null)
            ->contains(fn ($child): bool => $this->isCategoryChecked(node: $child, depth: $depth + 1));
    }

    /**
     * @return array{mode: string, shop_slug: ?string, flash_deal_id: int, offer_type: string, category_params: array<string, mixed>}
     */
    private function getLinkContext(array $data): array
    {
        if (isset($data[self::DATA_LINK_CONTEXT])) {
            return $data[self::DATA_LINK_CONTEXT];
        }

        $dataFrom = $data['dataFrom'] ?? null;
        $mode = $data[self::DATA_LINK_MODE] ?? match (true) {
            $dataFrom === self::DATA_FROM_SHOP && isset($data['shopSlug']) => StorefrontFilterOption::LINK_SHOP,
            $dataFrom === self::DATA_FROM_FLASH_DEALS => StorefrontFilterOption::LINK_FLASH_DEALS,
            default => StorefrontFilterOption::LINK_CATEGORY,
        };
        $categoryParams = [];

        if ($mode === StorefrontFilterOption::LINK_VENDORS) {
            foreach (StorefrontFilterOption::LEVEL_KEYS as $key) {
                if (request()->has($key)) {
                    $categoryParams[$key] = request($key);
                }
            }
        }

        return [
            'mode' => $mode,
            'shop_slug' => $mode === StorefrontFilterOption::LINK_SHOP ? $data['shopSlug'] : null,
            'flash_deal_id' => (int) ($data['web_config']['flash_deals']['id'] ?? 0),
            'offer_type' => (string) ($data['data']['offer_type'] ?? ''),
            'category_params' => $categoryParams,
        ];
    }

    private function getOptionsUrl(array $data, string $type, array $context): ?string
    {
        $baseUrl = $data[self::DATA_OPTIONS_URL] ?? null;

        if (! is_string($baseUrl) || $baseUrl === '') {
            return null;
        }

        $query = http_build_query([FilterOptionRequest::INPUT_TYPE => $type, ...FilterOptionRequest::linkQuery(context: $context)]);

        return $baseUrl.(str_contains($baseUrl, '?') ? '&' : '?').$query;
    }

    private function toCollection(mixed $value): Collection
    {
        return $value instanceof Collection ? $value : new Collection($value ?? []);
    }
}

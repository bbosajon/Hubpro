<?php

namespace App\Http\Requests\Customer\Product;

use App\Enums\StorefrontFilterOption;
use App\Services\New\ProductRetailService;
use Illuminate\Validation\Rule;

class FilterOptionRequest extends ListRequest
{
    public const INPUT_TYPE = 'type';

    public const INPUT_PARENT_ID = 'parent_id';

    public const INPUT_OFFSET = 'offset';

    public const INPUT_SEARCH = 'search';

    public const INPUT_LINK_MODE = 'link_mode';

    public const INPUT_LINK_SHOP = 'link_shop';

    public const INPUT_LINK_DEAL = 'link_deal';

    public const INPUT_LINK_OFFER = 'link_offer';

    private const LINK_CATEGORY_PREFIX = 'link_';

    public function rules(): array
    {
        return [
            ...parent::rules(),
            self::INPUT_TYPE => ['required', Rule::in(StorefrontFilterOption::types())],
            self::INPUT_PARENT_ID => ['nullable', 'required_if:'.self::INPUT_TYPE.','.StorefrontFilterOption::CATEGORIES, 'integer', 'min:1'],
            self::INPUT_OFFSET => ['nullable', 'integer', 'min:0'],
            self::INPUT_SEARCH => ['nullable', 'string', 'max:'.StorefrontFilterOption::SEARCH_MAX_LENGTH],
            'flash_deals_id' => ['nullable', 'integer', 'min:1'],
            'data_from' => ['nullable', 'string', 'max:50'],
            self::INPUT_LINK_MODE => ['nullable', Rule::in(StorefrontFilterOption::linkModes())],
            self::INPUT_LINK_SHOP => ['nullable', 'string', 'max:255'],
            self::INPUT_LINK_DEAL => ['nullable', 'integer', 'min:0'],
            self::INPUT_LINK_OFFER => ['nullable', Rule::in(ProductRetailService::STOREFRONT_OFFER_TYPES)],
            ...array_fill_keys(
                array_map(static fn (string $key): string => self::LINK_CATEGORY_PREFIX.$key, StorefrontFilterOption::LEVEL_KEYS),
                ['nullable', 'integer', 'min:0'],
            ),
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'type.required' => translate('Please select a valid filter'),
            'type.in' => translate('Please select a valid filter'),
            'parent_id.required_if' => translate('Please select a valid category'),
            'parent_id.integer' => translate('Please select a valid category'),
            'parent_id.min' => translate('Please select a valid category'),
            'offset.integer' => translate('Please provide a valid position in the list'),
            'offset.min' => translate('Please provide a valid position in the list'),
            'search.string' => translate('Please enter a valid search keyword'),
            'search.max' => translate('Please enter a shorter search keyword'),
            'flash_deals_id.integer' => translate('Please select a valid flash deal'),
            'flash_deals_id.min' => translate('Please select a valid flash deal'),
            'data_from.string' => translate('Please select a valid list'),
            'data_from.max' => translate('Please select a valid list'),
            'link_mode.in' => translate('Please select a valid list'),
            'link_shop.string' => translate('Please select a valid shop'),
            'link_shop.max' => translate('Please select a valid shop'),
            'link_deal.integer' => translate('Please select a valid flash deal'),
            'link_deal.min' => translate('Please select a valid flash deal'),
            'link_offer.in' => translate('Please select a valid offer type'),
            'link_category_id.integer' => translate('Please select a valid category'),
            'link_category_id.min' => translate('Please select a valid category'),
            'link_sub_category_id.integer' => translate('Please select a valid sub category'),
            'link_sub_category_id.min' => translate('Please select a valid sub category'),
            'link_sub_sub_category_id.integer' => translate('Please select a valid sub sub category'),
            'link_sub_sub_category_id.min' => translate('Please select a valid sub sub category'),
        ];
    }

    public function offset(): int
    {
        return max(0, (int) $this->input(self::INPUT_OFFSET, 0));
    }

    public function searchValue(): string
    {
        return mb_strtolower(trim((string) $this->input(self::INPUT_SEARCH, '')));
    }

    /**
     * @return array{mode: string, shop_slug: ?string, flash_deal_id: int, offer_type: string, category_params: array<string, mixed>}
     */
    public function linkContext(): array
    {
        $categoryParams = [];

        foreach (StorefrontFilterOption::LEVEL_KEYS as $key) {
            if ($this->has(self::LINK_CATEGORY_PREFIX.$key)) {
                $categoryParams[$key] = $this->input(self::LINK_CATEGORY_PREFIX.$key);
            }
        }

        return [
            'mode' => (string) ($this->input(self::INPUT_LINK_MODE) ?: StorefrontFilterOption::LINK_CATEGORY),
            'shop_slug' => $this->input(self::INPUT_LINK_SHOP),
            'flash_deal_id' => (int) $this->input(self::INPUT_LINK_DEAL, 0),
            'offer_type' => (string) $this->input(self::INPUT_LINK_OFFER, ''),
            'category_params' => $categoryParams,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function linkQuery(array $context): array
    {
        $query = [
            self::INPUT_LINK_MODE => $context['mode'],
            self::INPUT_LINK_SHOP => $context['shop_slug'],
            self::INPUT_LINK_DEAL => $context['flash_deal_id'] ?: null,
            self::INPUT_LINK_OFFER => $context['offer_type'] !== '' ? $context['offer_type'] : null,
        ];

        foreach ($context['category_params'] as $key => $value) {
            $query[self::LINK_CATEGORY_PREFIX.$key] = $value;
        }

        return array_filter($query, static fn ($value): bool => $value !== null);
    }
}

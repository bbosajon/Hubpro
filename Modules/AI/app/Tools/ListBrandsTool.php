<?php

namespace Modules\AI\app\Tools;

use App\Enums\BusinessModule;
use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use App\Services\New\BrandService;
use App\Services\New\ProductService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

class ListBrandsTool implements Tool
{
    private const ASSISTANT_LIST_CACHE_KEY = 'brands.assistant-list';

    public function __construct(
        private readonly BrandService $brandService,
        private readonly ProductService $productService,
    ) {}

    protected function businessModule(): string
    {
        return BusinessModule::RETAIL;
    }

    public function name(): string
    {
        return 'list_brands';
    }

    public function description(): string
    {
        return 'List the product BRANDS (manufacturers / labels like Samsung, Nike) available on this marketplace. '
            .'Brands are DISTINCT from stores/vendors/sellers — call this whenever the customer asks which brands '
            .'exist, wants the brand list, or asks what brands you carry. Use list_vendors for stores/sellers instead. '
            .'Optionally narrow by a name fragment.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('Optional brand name fragment to filter brands (optional).'),
            'limit' => $schema->integer()->description('Maximum brands to return (1–30, default 15).'),
        ];
    }

    public function handle(Request $request): string
    {
        if (! $this->productService->isBrandVisible()) {
            return json_encode(['total' => 0, 'brands' => []]);
        }

        $query = strtolower(trim((string) $request->string('query')));
        $limit = min(max((int) $request->integer('limit', 15), 1), 30);

        return AppCache::remember(
            group: [CacheGroup::AI, CacheGroup::BRANDS, CacheGroup::PRODUCTS],
            key: self::ASSISTANT_LIST_CACHE_KEY,
            params: ['module' => $this->businessModule(), 'locale' => app()->getLocale(), 'query' => $query, 'limit' => $limit],
            build: function () use ($query, $limit): string {
                $brands = $this->brandService->getActiveWithProductCounts(
                    limit: $limit,
                    nameLike: $query !== '' ? $query : null,
                )->map(fn (Model $brand) => [
                    'name' => (string) ($brand->name ?? ''),
                    'product_count' => (int) ($brand->brand_products_count ?? 0),
                ])->all();

                return json_encode(['total' => count($brands), 'brands' => $brands]);
            },
        );
    }
}

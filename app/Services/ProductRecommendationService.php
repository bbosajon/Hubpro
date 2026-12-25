<?php

namespace App\Services;

use App\Enums\CacheGroup;
use App\Models\CustomerSearch;
use App\Models\ProductView;
use App\Models\Tag;
use App\Services\Cache\AppCache;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\AI\AIProviders\AIProviderManager;
use Modules\AI\AIProviders\ClaudeProvider;
use Modules\AI\AIProviders\OpenAIProvider;
use Throwable;

class ProductRecommendationService
{
    private const DEFAULT_WEIGHTS = [
        'search' => 10,
        'view' => 9,
        'cart' => 6,
        'review' => 5,
        'rating' => 4,
        'wishlist' => 3,
        'order' => 1,
    ];

    private const DEFAULT_HALF_LIFE_DAYS = 14;

    private const ORDER_HALF_LIFE_DAYS = 2;

    private const DEFAULT_TAG_AFFINITY_WEIGHT = 1.5;

    private const DEFAULT_TAG_AFFINITY_CAP = 6;

    private const KEYWORD_TAG_CACHE_TTL_DAYS = 30;

    private const AI_TAG_VOCAB_LIMIT = 200;

    private const INTERACTED_PRODUCTS_CAP = 300;

    private const INTEREST_PROFILE_CACHE_KEY = 'recommendations.interest-profile';

    private ?bool $active = null;

    private ?array $config = null;

    /** @var array<int, float> */
    private array $scoreCache = [];

    public function isActive(): bool
    {
        if ($this->active === null) {
            $this->active = (bool) ($this->config()['status'] ?? false) && $this->resolveViewer() !== null;
        }

        return $this->active;
    }

    /** @return array{id: int, is_guest: bool}|null */
    protected function resolveViewer(): ?array
    {
        if (Auth::guard('customer')->check()) {
            return ['id' => (int) Auth::guard('customer')->id(), 'is_guest' => false];
        }

        $guestId = (int) session('guest_id');

        return $guestId > 0 ? ['id' => $guestId, 'is_guest' => true] : null;
    }

    public function recordView(int $productId): void
    {
        if (! $this->isActive() || $productId <= 0) {
            return;
        }

        $viewer = $this->resolveViewer();
        $existing = ProductView::firstOrCreate(
            ['customer_id' => $viewer['id'], 'is_guest' => $viewer['is_guest'], 'product_id' => $productId],
            ['view_count' => 1, 'viewed_at' => now()]
        );

        if ($existing->wasRecentlyCreated) {
            return;
        }

        if (! $existing->viewed_at || $existing->viewed_at->lt(now()->startOfDay())) {
            $existing->increment('view_count');
            $existing->forceFill(['viewed_at' => now()])->save();
        }
    }

    public function recordSearch(?string $keyword): void
    {
        if (! $this->isActive()) {
            return;
        }
        $keyword = trim(mb_strtolower(preg_replace('/\s+/', ' ', (string) $keyword)));
        if ($keyword === '') {
            return;
        }

        $viewer = $this->resolveViewer();
        $tagIds = $this->resolveKeywordTags($keyword);
        $existing = CustomerSearch::firstOrCreate(
            ['customer_id' => $viewer['id'], 'is_guest' => $viewer['is_guest'], 'keyword' => $keyword],
            ['tag_ids' => $tagIds, 'search_count' => 1, 'searched_at' => now()]
        );

        if ($existing->wasRecentlyCreated) {
            return;
        }

        if (! $existing->searched_at || $existing->searched_at->lt(now()->startOfDay())) {
            $existing->increment('search_count');
            $existing->forceFill(['searched_at' => now(), 'tag_ids' => $tagIds])->save();
        }
    }

    public function reorder($products)
    {
        if (! $this->isActive() || empty($products)) {
            return $products;
        }

        if ($products instanceof LengthAwarePaginator) {
            $products->setCollection($this->sortByScore(collect($products->getCollection())));

            return $products;
        }

        if ($products instanceof Collection) {
            return $this->sortByScore($products);
        }

        return $products;
    }

    public function prime(array $productIds): void
    {
        if (! $this->isActive()) {
            return;
        }

        $missing = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        $missing = array_diff($missing, array_keys($this->scoreCache));
        if (empty($missing)) {
            return;
        }

        foreach ($missing as $id) {
            $this->scoreCache[$id] = 0.0;
        }

        $weights = $this->config()['weights'];
        $halfLife = $this->config()['half_life_days'];
        $viewer = $this->resolveViewer();

        foreach ($this->fetchActivityRows($viewer, $missing) as $row) {
            $weight = (float) ($weights[$row->activity] ?? 0);
            if ($weight <= 0) {
                continue;
            }
            $signalHalfLife = $row->activity === 'order' ? self::ORDER_HALF_LIFE_DAYS : $halfLife;
            $this->scoreCache[(int) $row->product_id] += $weight * (float) $row->qty * $this->decay($row->event_time, $signalHalfLife);
        }

        $this->addInterestScores($viewer, $missing);
    }

    public function getScore(int $productId): float
    {
        return $this->scoreCache[$productId] ?? 0.0;
    }

    private function sortByScore(Collection $products): Collection
    {
        $list = $products->values();
        $this->prime($list->pluck('id')->all());

        $indexed = [];
        foreach ($list as $index => $product) {
            $indexed[] = ['product' => $product, 'index' => $index, 'score' => $this->getScore((int) $product->id)];
        }

        usort($indexed, fn ($a, $b) => ($b['score'] <=> $a['score']) ?: ($a['index'] <=> $b['index']));

        return collect(array_column($indexed, 'product'));
    }

    /** @param array{id: int, is_guest: bool} $viewer */
    private function addInterestScores(array $viewer, array $productIds): void
    {
        $config = $this->config();
        $searchWeight = (float) ($config['weights']['search'] ?? 0);
        $tagWeight = (float) $config['tag_affinity_weight'];
        $tagCap = (float) $config['tag_affinity_cap'];
        $halfLife = $config['half_life_days'];

        if ($searchWeight <= 0 && $tagWeight <= 0) {
            return;
        }

        $profile = $this->getInterestProfile($viewer);
        $affinityTags = $profile['affinity_tags'];
        $searches = $profile['searches'];

        $productTags = $this->fetchProductTagMap($productIds);

        foreach ($productIds as $pid) {
            $productTagIds = $productTags[$pid] ?? [];
            if (empty($productTagIds)) {
                continue;
            }

            if ($tagWeight > 0) {
                $overlap = count(array_intersect($productTagIds, $affinityTags));
                if ($overlap > 0) {
                    $this->scoreCache[$pid] += min($tagCap, $tagWeight * $overlap);
                }
            }

            if ($searchWeight > 0) {
                $bestSearchTime = null;
                foreach ($searches as $search) {
                    if (array_intersect($productTagIds, $search['tag_ids'])) {
                        $bestSearchTime = $bestSearchTime === null ? $search['ts'] : max($bestSearchTime, $search['ts']);
                    }
                }
                if ($bestSearchTime !== null) {
                    $this->scoreCache[$pid] += $searchWeight * $this->decay($bestSearchTime, $halfLife);
                }
            }
        }
    }

    /**
     * @param  array{id: int, is_guest: bool}  $viewer
     * @return array{affinity_tags: int[], searches: array<int, array{tag_ids:int[], ts:int|null}>}
     */
    private function getInterestProfile(array $viewer): array
    {
        $halfLife = $this->config()['half_life_days'];

        return AppCache::remember(
            group: [CacheGroup::TAXONOMY, CacheGroup::AI],
            key: self::INTEREST_PROFILE_CACHE_KEY,
            params: ['customer_id' => $viewer['id'], 'is_guest' => $viewer['is_guest']],
            build: function () use ($viewer, $halfLife): array {
                $interactedIds = $this->fetchInteractedProductIds($viewer);
                $tagsByProduct = $this->fetchProductTagMap($interactedIds);

                $affinity = [];
                foreach ($interactedIds as $pid) {
                    foreach ($tagsByProduct[$pid] ?? [] as $tagId) {
                        $affinity[$tagId] = true;
                    }
                }

                $searches = CustomerSearch::where('customer_id', $viewer['id'])
                    ->where('is_guest', $viewer['is_guest'])
                    ->where('searched_at', '>=', now()->subDays(2 * $halfLife))
                    ->get(['tag_ids', 'searched_at'])
                    ->map(fn ($search) => [
                        'tag_ids' => array_map('intval', (array) $search->tag_ids),
                        'ts' => $search->searched_at?->timestamp,
                    ])->all();

                foreach ($searches as $search) {
                    foreach ($search['tag_ids'] as $tagId) {
                        $affinity[$tagId] = true;
                    }
                }

                return ['affinity_tags' => array_keys($affinity), 'searches' => $searches];
            },
        );
    }

    /** @param array{id: int, is_guest: bool} $viewer */
    private function fetchActivityRows(array $viewer, array $productIds)
    {
        $customerId = $viewer['id'];
        $isGuest = $viewer['is_guest'];

        $activities = [
            DB::table('product_views')
                ->whereIn('product_id', $productIds)->where('customer_id', $customerId)->where('is_guest', $isGuest)
                ->selectRaw("product_id, view_count as qty, viewed_at as event_time, 'view' as activity"),
            DB::table('carts')
                ->whereIn('product_id', $productIds)->where('customer_id', $customerId)->where('is_guest', $isGuest)
                ->selectRaw("product_id, 1 as qty, created_at as event_time, 'cart' as activity"),
            DB::table('order_details')
                ->join('orders', 'orders.id', '=', 'order_details.order_id')
                ->whereIn('order_details.product_id', $productIds)->where('orders.customer_id', $customerId)->where('orders.is_guest', $isGuest)
                ->selectRaw("order_details.product_id as product_id, 1 as qty, orders.created_at as event_time, 'order' as activity"),
        ];

        if (! $isGuest) {
            $activities[] = DB::table('wishlists')
                ->whereIn('product_id', $productIds)->where('customer_id', $customerId)
                ->selectRaw("product_id, 1 as qty, created_at as event_time, 'wishlist' as activity");
            $activities[] = DB::table('reviews')
                ->whereIn('product_id', $productIds)->where('customer_id', $customerId)->where('rating', '>', 0)
                ->selectRaw("product_id, 1 as qty, created_at as event_time, 'rating' as activity");
            $activities[] = DB::table('reviews')
                ->whereIn('product_id', $productIds)->where('customer_id', $customerId)
                ->whereNotNull('comment')->where('comment', '!=', '')
                ->selectRaw("product_id, 1 as qty, created_at as event_time, 'review' as activity");
        }

        return $this->unionAll(queries: $activities)->get();
    }

    /** @param array{id: int, is_guest: bool} $viewer */
    private function fetchInteractedProductIds(array $viewer): array
    {
        $cap = self::INTERACTED_PRODUCTS_CAP;
        $customerId = $viewer['id'];
        $isGuest = $viewer['is_guest'];

        $interactions = [
            DB::table('product_views')->where('customer_id', $customerId)->where('is_guest', $isGuest)->orderByDesc('id')->limit($cap)->select('product_id'),
            DB::table('carts')->where('customer_id', $customerId)->where('is_guest', $isGuest)->orderByDesc('id')->limit($cap)->select('product_id'),
            DB::table('order_details')
                ->join('orders', 'orders.id', '=', 'order_details.order_id')
                ->where('orders.customer_id', $customerId)->where('orders.is_guest', $isGuest)->orderByDesc('order_details.id')->limit($cap)
                ->select('order_details.product_id as product_id'),
        ];

        if (! $isGuest) {
            $interactions[] = DB::table('wishlists')->where('customer_id', $customerId)->orderByDesc('id')->limit($cap)->select('product_id');
            $interactions[] = DB::table('reviews')->where('customer_id', $customerId)->orderByDesc('id')->limit($cap)->select('product_id');
        }

        return $this->unionAll(queries: $interactions)
            ->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** @param array<int, Builder> $queries */
    private function unionAll(array $queries): Builder
    {
        $union = array_shift($queries);
        foreach ($queries as $query) {
            $union->unionAll($query);
        }

        return $union;
    }

    /** @return array<int, int[]> */
    private function fetchProductTagMap(array $productIds): array
    {
        if (empty($productIds)) {
            return [];
        }
        $map = [];
        DB::table('product_tag')->whereIn('product_id', $productIds)->get(['product_id', 'tag_id'])
            ->each(function ($row) use (&$map) {
                $map[(int) $row->product_id][] = (int) $row->tag_id;
            });

        return $map;
    }

    private function resolveKeywordTags(string $keyword): array
    {
        return Cache::remember(
            'rec_keyword_tags_'.md5($keyword),
            now()->addDays(self::KEYWORD_TAG_CACHE_TTL_DAYS),
            function () use ($keyword) {
                $literal = Tag::where('tag', 'like', "%{$keyword}%")
                    ->orWhereIn('tag', explode(' ', $keyword))
                    ->pluck('id')->map(fn ($id) => (int) $id)->all();

                if (! empty($literal)) {
                    return array_values(array_unique($literal));
                }

                return $this->aiBridgeKeywordToTags($keyword);
            }
        );
    }

    /** @return int[] */
    private function aiBridgeKeywordToTags(string $keyword): array
    {
        if (! getActiveAIProviderConfig()) {
            return [];
        }

        try {
            $vocabulary = Tag::orderByDesc('visit_count')->limit(self::AI_TAG_VOCAB_LIMIT)->pluck('tag', 'id');
            if ($vocabulary->isEmpty()) {
                return [];
            }

            $prompt = "From the tag list below, return ONLY the tags (comma-separated, exact spelling) that best match the shopping search \"{$keyword}\". "
                .'If none are relevant, return an empty line. Tags: '.$vocabulary->values()->implode(', ');

            $response = (new AIProviderManager([new OpenAIProvider, new ClaudeProvider]))
                ->getAvailableProviderObject()
                ->generate(prompt: $prompt, imageUrl: null, options: ['max_tokens' => 120]);

            $matched = collect(explode(',', strtolower($response)))->map(fn ($t) => trim($t))->filter()->all();
            if (empty($matched)) {
                return [];
            }

            return $vocabulary
                ->filter(fn ($tag) => in_array(strtolower($tag), $matched, true))
                ->keys()->map(fn ($id) => (int) $id)->all();
        } catch (Throwable $exception) {
            return [];
        }
    }

    private function decay($eventTime, int $halfLife): float
    {
        $timestamp = is_numeric($eventTime) ? (int) $eventTime : ($eventTime ? strtotime($eventTime) : time());
        $ageDays = max(0, (time() - $timestamp) / 86400);

        return pow(0.5, $ageDays / $halfLife);
    }

    private function config(): array
    {
        if ($this->config === null) {
            $stored = getWebConfig(name: 'product_recommendation_setup');
            $stored = is_array($stored) ? $stored : [];
            $this->config = [
                'status' => (int) ($stored['status'] ?? 0),
                'weights' => self::DEFAULT_WEIGHTS,
                'half_life_days' => self::DEFAULT_HALF_LIFE_DAYS,
                'tag_affinity_weight' => self::DEFAULT_TAG_AFFINITY_WEIGHT,
                'tag_affinity_cap' => self::DEFAULT_TAG_AFFINITY_CAP,
            ];
        }

        return $this->config;
    }
}

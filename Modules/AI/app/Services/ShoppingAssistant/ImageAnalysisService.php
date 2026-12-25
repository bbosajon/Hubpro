<?php

namespace Modules\AI\app\Services\ShoppingAssistant;

use App\Enums\CacheGroup;
use App\Services\Cache\AppCache;
use Illuminate\Support\Facades\Log;
use Modules\AI\AIProviders\AIProviderManager;

class ImageAnalysisService
{
    private const PROMPT = 'Analyze this product image. Return ONLY a valid JSON object — no extra text — with exactly these keys: "keywords" (array of 3-6 search terms: product type, color, material, style, brand if visible), "category" (most likely product category string), "attributes" (object of specific key-value pairs such as color, material, style, gender). Example: {"keywords":["blue cotton t-shirt","casual wear","men fashion"],"category":"clothing","attributes":{"color":"blue","material":"cotton","style":"casual","gender":"men"}}.';

    private const ANALYSIS_CACHE_KEY = 'images.product-analysis';

    public function __construct(private readonly AIProviderManager $providerManager) {}

    public function extractProductKeywords(string $imageUrl): array
    {
        $analysis = AppCache::remember(
            group: CacheGroup::AI,
            key: self::ANALYSIS_CACHE_KEY,
            params: ['image_url' => $imageUrl],
            build: fn (): array => $this->analyze($imageUrl),
        );

        if (empty($analysis['keywords']) && empty($analysis['category']) && empty($analysis['attributes'])) {
            AppCache::forget(group: CacheGroup::AI, key: self::ANALYSIS_CACHE_KEY, params: ['image_url' => $imageUrl]);
        }

        return $analysis;
    }

    private function analyze(string $imageUrl): array
    {
        try {
            $provider = $this->providerManager->getAvailableProviderObject();
            $raw = $provider->generate(prompt: self::PROMPT, imageUrl: $imageUrl, options: ['max_tokens' => 256]);
        } catch (\Throwable $e) {
            Log::warning('AI image analysis: provider call failed', ['error' => $e->getMessage()]);

            return ['keywords' => [], 'category' => '', 'attributes' => []];
        }

        $json = $this->decodeModelJson($raw);
        if (! is_array($json)) {
            Log::warning('AI image analysis: no parseable JSON in response', ['raw' => mb_substr((string) $raw, 0, 300)]);

            return ['keywords' => [], 'category' => '', 'attributes' => []];
        }

        return [
            'keywords' => array_slice(array_map([$this, 'cleanToken'], (array) ($json['keywords'] ?? [])), 0, 6),
            'category' => $this->cleanToken((string) ($json['category'] ?? '')),
            'attributes' => $this->cleanAttributes((array) ($json['attributes'] ?? [])),
        ];
    }

    private function decodeModelJson(string $raw): mixed
    {
        $text = trim($raw);

        if (str_starts_with($text, '```')) {
            $text = trim(preg_replace('/^```[a-zA-Z]*\s*|\s*```$/', '', $text));
        }

        $decoded = json_decode($text, associative: true);
        if (is_array($decoded)) {
            return $decoded;
        }

        if (preg_match('/\{.*\}/s', $text, $match)) {
            return json_decode($match[0], associative: true);
        }

        return null;
    }

    private function cleanToken(mixed $value): string
    {
        $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $value);
        $value = trim(preg_replace('/\s{2,}/', ' ', $value));

        return mb_substr($value, 0, 50);
    }

    private function cleanAttributes(array $attributes): array
    {
        $clean = [];
        foreach ($attributes as $key => $value) {
            if (! is_scalar($value)) {
                continue;
            }
            $cleanKey = $this->cleanToken($key);
            if ($cleanKey !== '') {
                $clean[$cleanKey] = $this->cleanToken($value);
            }
            if (count($clean) >= 6) {
                break;
            }
        }

        return $clean;
    }
}

<?php

namespace Tests\Feature\View;

use App\View\Composers\WebConfigComposer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\Feature\View\Frozen\PreRefactorWebConfigComposer;
use Tests\TestCase;

class WebConfigComposerTest extends TestCase
{
    private const REMOVED_KEYS = ['digital_product_authors'];

    private const PUBLISHING_HOUSE_KEYS = ['publishing_houses_header', 'publishing_houses'];

    private const PUBLISHING_HOUSE_ROW_FIELDS = ['id', 'name', 'publishing_house_products_count'];

    private const FLASH_DEAL_PRODUCTS_KEY = 'flash_deals_products';

    /** @return array{payload: string, queries: int} */
    private function measureBuild(string $composerClass): array
    {
        $composer = $this->app->make($composerClass);
        $build = new ReflectionMethod($composer, 'build');

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();

        $payload = json_encode($this->comparablePayload(webConfig: $build->invoke($composer)));

        $queries = count(DB::connection()->getQueryLog());
        DB::connection()->disableQueryLog();

        return ['payload' => $payload, 'queries' => $queries];
    }

    /** @return array<string, mixed> */
    private function comparablePayload(array $webConfig): array
    {
        $webConfig = array_diff_key($webConfig, array_flip(self::REMOVED_KEYS));

        foreach (self::PUBLISHING_HOUSE_KEYS as $key) {
            $webConfig[$key] = collect($webConfig[$key])
                ->map(fn ($row): array => array_combine(self::PUBLISHING_HOUSE_ROW_FIELDS, array_map(fn (string $field) => $row[$field], self::PUBLISHING_HOUSE_ROW_FIELDS)))
                ->values()
                ->all();
        }

        $flashDealProducts = $webConfig[self::FLASH_DEAL_PRODUCTS_KEY];
        $webConfig[self::FLASH_DEAL_PRODUCTS_KEY] = $flashDealProducts instanceof LengthAwarePaginator
            ? array_map(fn (Model $product): int => (int) $product->id, $flashDealProducts->items())
            : $flashDealProducts;

        return $webConfig;
    }

    public function test_build_output_is_identical_to_the_pre_refactor_build(): void
    {
        $this->freezeSecond();

        $this->measureBuild(PreRefactorWebConfigComposer::class);

        $preRefactor = $this->measureBuild(PreRefactorWebConfigComposer::class);
        $current = $this->measureBuild(WebConfigComposer::class);

        $this->assertSame($preRefactor['payload'], $current['payload']);
    }

    public function test_build_runs_fewer_queries_than_the_pre_refactor_build(): void
    {
        $this->measureBuild(PreRefactorWebConfigComposer::class);

        $preRefactor = $this->measureBuild(PreRefactorWebConfigComposer::class);
        $current = $this->measureBuild(WebConfigComposer::class);

        $this->assertLessThan($preRefactor['queries'], $current['queries']);
    }

    public function test_repeated_builds_on_one_instance_return_the_same_payload(): void
    {
        $this->freezeSecond();

        $composer = $this->app->make(WebConfigComposer::class);
        $build = new ReflectionMethod($composer, 'build');

        $this->assertSame(json_encode($build->invoke($composer)), json_encode($build->invoke($composer)));
    }
}

<?php

namespace Tests\Feature\Migration;

use App\Models\Brand;
use App\Models\BusinessSetting;
use App\Models\Category;
use App\Models\Product;
use App\Traits\UpdateClass;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UpdatePathCountsTest extends TestCase
{
    use DatabaseTransactions;

    private const FIXTURE_FIRST_ID = 950000;

    private const FIXTURE_COUNT = 1100;

    private object $updater;

    protected function setUp(): void
    {
        parent::setUp();

        $this->updater = new class
        {
            use UpdateClass;
        };
    }

    public function test_setup_guide_flags_match_the_collection_count_logic(): void
    {
        BusinessSetting::where('type', 'setup_guide_requirements_for_admin')->delete();

        $this->updater->addOrUpdateSetupGuideCacheKey();

        $flags = $this->setupGuideFlags();

        $this->assertSame(Category::all()->count() > 0 ? 1 : 0, $flags['category_setup']);
        $this->assertSame(Brand::all()->count() > 0 ? 1 : 0, $flags['brand_setup']);
        $this->assertSame(Product::all()->count() > 0 ? 1 : 0, $flags['add_new_product']);
    }

    public function test_back_fill_spanning_several_chunks_matches_the_unchunked_result(): void
    {
        $this->seedFixtureProducts();
        $fixtureIds = range(self::FIXTURE_FIRST_ID, self::FIXTURE_FIRST_ID + self::FIXTURE_COUNT - 1);

        $this->backFillUnchunked($fixtureIds);
        $expected = $this->categoryColumns($fixtureIds);

        $this->clearCategoryColumns($fixtureIds);
        $this->updater->getInsertDataOfVersion('14.0');
        $actual = $this->categoryColumns($fixtureIds);

        $this->assertCount(self::FIXTURE_COUNT, $actual);
        $this->assertEquals($expected, $actual);
        $this->assertNotNull($actual[self::FIXTURE_FIRST_ID + self::FIXTURE_COUNT - 1]['sub_sub_category_id']);
    }

    private function setupGuideFlags(): array
    {
        $row = BusinessSetting::where('type', 'setup_guide_requirements_for_admin')->first();

        return json_decode($row->value, true);
    }

    private function seedFixtureProducts(): void
    {
        $rows = [];
        for ($offset = 0; $offset < self::FIXTURE_COUNT; $offset++) {
            $id = self::FIXTURE_FIRST_ID + $offset;
            $rows[] = [
                'id' => $id,
                'name' => 'Back-fill fixture '.$id,
                'slug' => 'back-fill-fixture-'.$id,
                'category_ids' => json_encode([
                    ['id' => (string) (1 + $offset % 7), 'position' => 1],
                    ['id' => (string) (10 + $offset % 5), 'position' => 2],
                    ['id' => (string) (20 + $offset % 3), 'position' => 3],
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        foreach (array_chunk($rows, 200) as $batch) {
            DB::table('products')->insert($batch);
        }
    }

    private function backFillUnchunked(array $ids): void
    {
        $products = Product::whereIn('id', $ids)->get();
        foreach ($products as $product) {
            $categories = json_decode($product->category_ids, true);
            $i = 0;
            foreach ($categories as $category) {
                if ($i == 0) {
                    $product->category_id = $category['id'];
                } elseif ($i == 1) {
                    $product->sub_category_id = $category['id'];
                } elseif ($i == 2) {
                    $product->sub_sub_category_id = $category['id'];
                }

                $product->save();
                $i++;
            }
        }
    }

    private function clearCategoryColumns(array $ids): void
    {
        DB::table('products')->whereIn('id', $ids)->update([
            'category_id' => null,
            'sub_category_id' => null,
            'sub_sub_category_id' => null,
        ]);
    }

    private function categoryColumns(array $ids): array
    {
        return DB::table('products')
            ->whereIn('id', $ids)
            ->orderBy('id')
            ->get(['id', 'category_id', 'sub_category_id', 'sub_sub_category_id'])
            ->keyBy('id')
            ->map(fn ($row) => (array) $row)
            ->all();
    }
}

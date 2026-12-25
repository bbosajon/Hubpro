<?php

namespace Tests\Feature\Category;

use App\Models\Admin;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\TaxModule\app\Services\New\SystemTaxSetupService;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class SubCategoryDeleteTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private int $categoryId;

    private int $firstSubId;

    private int $secondSubId;

    private int $firstSubSubId;

    private int $secondSubSubId;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->categoryId = $this->insertCategory(name: 'Delete tree root', parentId: 0, position: 0);
        $this->firstSubId = $this->insertCategory(name: 'Delete tree sub one', parentId: $this->categoryId, position: 1);
        $this->secondSubId = $this->insertCategory(name: 'Delete tree sub two', parentId: $this->categoryId, position: 1);
        $this->firstSubSubId = $this->insertCategory(name: 'Delete tree leaf one', parentId: $this->firstSubId, position: 2);
        $this->secondSubSubId = $this->insertCategory(name: 'Delete tree leaf two', parentId: $this->secondSubId, position: 2);
    }

    public function test_a_sub_category_with_products_is_not_deleted_without_a_move_target(): void
    {
        $product = $this->productUnder(subId: $this->firstSubId, subSubId: $this->firstSubSubId);

        $this->actingAs($this->admin(), 'admin')
            ->post('admin/retail/sub-category/delete', ['id' => $this->firstSubId])
            ->assertSessionHasErrors('category_id');

        $this->assertTrue(DB::table('categories')->where('id', $this->firstSubId)->exists());
        $this->assertSame($this->firstSubId, (int) $product->refresh()->sub_category_id);
    }

    public function test_deleting_a_sub_category_moves_its_products_to_the_target_path(): void
    {
        $product = $this->productUnder(subId: $this->firstSubId, subSubId: $this->firstSubSubId);

        $this->actingAs($this->admin(), 'admin')
            ->post('admin/retail/sub-category/delete', ['id' => $this->firstSubId, 'category_id' => $this->secondSubId])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $product->refresh();

        $this->assertFalse(DB::table('categories')->whereIn('id', [$this->firstSubId, $this->firstSubSubId])->exists());
        $this->assertSame($this->categoryId, (int) $product->category_id);
        $this->assertSame($this->secondSubId, (int) $product->sub_category_id);
        $this->assertNull($product->sub_sub_category_id);
    }

    public function test_deleting_a_sub_sub_category_needs_a_target_and_moves_its_products(): void
    {
        $product = $this->productUnder(subId: $this->firstSubId, subSubId: $this->firstSubSubId);
        $admin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->post('admin/retail/sub-sub-category/delete', ['id' => $this->firstSubSubId])
            ->assertSessionHasErrors('category_id');

        $this->assertTrue(DB::table('categories')->where('id', $this->firstSubSubId)->exists());

        $this->actingAs($admin, 'admin')
            ->post('admin/retail/sub-sub-category/delete', ['id' => $this->firstSubSubId, 'category_id' => $this->secondSubSubId])
            ->assertSessionHasNoErrors();

        $product->refresh();

        $this->assertFalse(DB::table('categories')->where('id', $this->firstSubSubId)->exists());
        $this->assertSame([$this->categoryId, $this->secondSubId, $this->secondSubSubId], [
            (int) $product->category_id,
            (int) $product->sub_category_id,
            (int) $product->sub_sub_category_id,
        ]);
    }

    public function test_an_empty_sub_category_is_deleted_without_a_target(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->post('admin/retail/sub-category/delete', ['id' => $this->secondSubId])
            ->assertSessionHasNoErrors();

        $this->assertFalse(DB::table('categories')->where('id', $this->secondSubId)->exists());
    }

    public function test_a_sub_category_update_asks_for_no_tax_under_category_wise_tax(): void
    {
        $config = app(SystemTaxSetupService::class)->getCachedSystemTaxConfig();
        $this->partialMock(SystemTaxSetupService::class, function ($mock) use ($config): void {
            $mock->shouldReceive('getCachedSystemTaxConfig')->andReturn(['categoryWiseTax' => true] + $config);
        });

        $this->actingAs($this->admin(), 'admin')
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->post('admin/retail/sub-category/update/'.$this->firstSubId, [
                'id' => $this->firstSubId,
                'position' => 1,
                'lang' => ['en'],
                'name' => ['Delete tree sub renamed'],
                'parent_id' => $this->categoryId,
                'priority' => 1,
            ])
            ->assertOk();

        $this->assertSame('Delete tree sub renamed', DB::table('categories')->where('id', $this->firstSubId)->value('name'));
    }

    public function test_every_category_list_renders_the_move_target_modal(): void
    {
        $this->applyHttpViewSettings();
        $admin = $this->admin();

        foreach (['admin/retail/category/view', 'admin/retail/sub-category/view', 'admin/retail/sub-sub-category/view'] as $uri) {
            $this->actingAs($admin, 'admin')
                ->get($uri)
                ->assertOk()
                ->assertSee('id="select-category-modal"', false)
                ->assertSee('class="btn btn-outline-danger icon-btn delete-category"', false);
        }
    }

    private function insertCategory(string $name, int $parentId, int $position): int
    {
        return (int) DB::table('categories')->insertGetId([
            'business_module' => 'retail',
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(6),
            'parent_id' => $parentId,
            'position' => $position,
            'home_status' => 1,
            'priority' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function productUnder(int $subId, int $subSubId): Product
    {
        $product = Product::query()->withoutGlobalScopes()->where('business_module', 'retail')->first();

        if ($product === null) {
            $this->markTestSkipped('Test database has no retail product.');
        }

        DB::table('products')->where('id', $product->id)->update([
            'category_id' => $this->categoryId,
            'sub_category_id' => $subId,
            'sub_sub_category_id' => $subSubId,
            'category_ids' => json_encode([
                ['id' => (string) $this->categoryId, 'position' => 1],
                ['id' => (string) $subId, 'position' => 2],
                ['id' => (string) $subSubId, 'position' => 3],
            ]),
        ]);

        return $product->refresh();
    }

    private function admin(): Admin
    {
        return Admin::query()->orderBy('id')->firstOrFail();
    }
}

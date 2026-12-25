<?php

namespace Tests\Feature\Product;

use App\Models\Admin;
use App\Models\Product;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class BrandAttributeDeleteGuardTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_a_brand_with_products_is_not_deleted_without_a_move_target(): void
    {
        $brandId = $this->insertBrand('Guarded brand');
        $product = $this->retailProduct();
        DB::table('products')->where('id', $product->id)->update(['brand_id' => $brandId]);

        $this->actingAs($this->admin(), 'admin')
            ->post('admin/retail/brand/delete', ['id' => $brandId])
            ->assertSessionHasErrors('brand_id');

        $this->assertTrue(DB::table('brands')->where('id', $brandId)->exists());
        $this->assertSame($brandId, (int) $product->refresh()->brand_id);
    }

    public function test_deleting_a_brand_moves_its_products_to_the_target(): void
    {
        $brandId = $this->insertBrand('Moving brand');
        $targetId = $this->insertBrand('Target brand');
        $product = $this->retailProduct();
        DB::table('products')->where('id', $product->id)->update(['brand_id' => $brandId]);

        $this->actingAs($this->admin(), 'admin')
            ->post('admin/retail/brand/delete', ['id' => $brandId, 'brand_id' => $targetId])
            ->assertSessionHasNoErrors();

        $this->assertFalse(DB::table('brands')->where('id', $brandId)->exists());
        $this->assertSame($targetId, (int) $product->refresh()->brand_id);
    }

    public function test_the_brand_status_toggle_answers_not_found_for_an_unknown_brand(): void
    {
        $unknownId = (int) DB::table('brands')->max('id') + 1000;

        $this->actingAs($this->admin(), 'admin')
            ->postJson('admin/retail/brand/status-update', ['id' => $unknownId, 'status' => 1])
            ->assertNotFound()
            ->assertJsonPath('success', 0);
    }

    public function test_the_brand_status_toggle_succeeds_when_the_status_is_unchanged(): void
    {
        $brandId = $this->insertBrand('Steady brand');

        $this->actingAs($this->admin(), 'admin')
            ->postJson('admin/retail/brand/status-update', ['id' => $brandId, 'status' => 1])
            ->assertOk()
            ->assertJsonPath('success', 1);
    }

    public function test_an_attribute_used_by_products_is_not_deleted(): void
    {
        $attributeId = $this->insertAttribute('Guarded attribute');
        $product = $this->retailProduct();
        DB::table('products')->where('id', $product->id)->update([
            'attributes' => json_encode([(string) $attributeId]),
            'choice_options' => json_encode([['name' => 'choice_'.$attributeId, 'title' => 'Guarded attribute', 'options' => ['S']]]),
        ]);

        $this->actingAs($this->admin(), 'admin')
            ->postJson('admin/retail/attribute/delete', ['id' => $attributeId])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.error_code', 'id');

        $this->assertTrue(DB::table('attributes')->where('id', $attributeId)->exists());
    }

    public function test_an_unused_attribute_is_deleted(): void
    {
        $attributeId = $this->insertAttribute('Unused attribute');

        $this->actingAs($this->admin(), 'admin')
            ->postJson('admin/retail/attribute/delete', ['id' => $attributeId])
            ->assertOk();

        $this->assertFalse(DB::table('attributes')->where('id', $attributeId)->exists());
    }

    public function test_the_wholesale_brand_status_toggle_answers_not_found_for_an_unknown_brand(): void
    {
        $unknownId = (int) DB::table('brands')->max('id') + 1000;

        $this->actingAs($this->admin(), 'admin')
            ->postJson('admin/wholesale/brand/status-update', ['id' => $unknownId, 'status' => 1])
            ->assertNotFound()
            ->assertJsonPath('success', 0);
    }

    public function test_a_wholesale_attribute_used_by_products_is_not_deleted(): void
    {
        $attributeId = $this->insertAttribute('Guarded wholesale attribute', businessModule: 'wholesale');
        $product = Product::query()->withoutGlobalScopes()->where('business_module', 'wholesale')->first();

        if ($product === null) {
            $this->markTestSkipped('Test database has no wholesale product.');
        }

        DB::table('products')->where('id', $product->id)->update(['attributes' => json_encode([(string) $attributeId])]);

        $this->actingAs($this->admin(), 'admin')
            ->postJson('admin/wholesale/attribute/delete', ['id' => $attributeId])
            ->assertUnprocessable()
            ->assertJsonPath('errors.0.error_code', 'id');

        $this->assertTrue(DB::table('attributes')->where('id', $attributeId)->exists());
    }

    public function test_a_retail_product_does_not_block_a_wholesale_attribute_delete(): void
    {
        $attributeId = $this->insertAttribute('Wholesale only attribute', businessModule: 'wholesale');
        DB::table('products')->where('id', $this->retailProduct()->id)->update(['attributes' => json_encode([(string) $attributeId])]);

        $this->actingAs($this->admin(), 'admin')
            ->postJson('admin/wholesale/attribute/delete', ['id' => $attributeId])
            ->assertOk();

        $this->assertFalse(DB::table('attributes')->where('id', $attributeId)->exists());
    }

    private function insertBrand(string $name): int
    {
        return (int) DB::table('brands')->insertGetId([
            'business_module' => 'retail',
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(6),
            'image' => 'def.png',
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertAttribute(string $name, string $businessModule = 'retail'): int
    {
        return (int) DB::table('attributes')->insertGetId([
            'business_module' => $businessModule,
            'name' => $name.' '.Str::random(6),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function retailProduct(): Product
    {
        $product = Product::query()->withoutGlobalScopes()->where('business_module', 'retail')->first();

        if ($product === null) {
            $this->markTestSkipped('Test database has no retail product.');
        }

        return $product;
    }

    private function admin(): Admin
    {
        return Admin::query()->orderBy('id')->firstOrFail();
    }
}

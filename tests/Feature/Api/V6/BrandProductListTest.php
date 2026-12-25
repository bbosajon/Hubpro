<?php

namespace Tests\Feature\Api\V6;

use App\Models\Brand;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class BrandProductListTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    #[Test]
    public function a_disabled_brand_answers_brand_unavailable_instead_of_not_found(): void
    {
        $brand = $this->createBrand(status: 0);

        $this->getJson('api/v6/brands/'.$brand->id.'/products', ['lang' => 'en'])
            ->assertForbidden()
            ->assertJsonPath('identical_code', 'brand_unavailable_403')
            ->assertJsonPath('message', 'This brand is not available right now')
            ->assertJsonPath('content', null);
    }

    #[Test]
    public function a_brand_id_that_does_not_exist_still_answers_not_found(): void
    {
        $this->getJson('api/v6/brands/'.((int) Brand::query()->max('id') + 1000).'/products', ['lang' => 'en'])
            ->assertNotFound()
            ->assertJsonPath('identical_code', 'brand_not_found_404');
    }

    #[Test]
    public function an_active_brand_lists_its_products(): void
    {
        $brand = $this->createBrand(status: 1);

        $this->getJson('api/v6/brands/'.$brand->id.'/products', ['lang' => 'en'])
            ->assertOk()
            ->assertJsonPath('identical_code', 'data_fetched_200')
            ->assertJsonPath('content.data', []);
    }

    private function createBrand(int $status): Brand
    {
        $name = 'Brand '.Str::random(8);

        return Brand::query()->create([
            'name' => $name,
            'slug' => Str::slug($name),
            'image' => 'def.png',
            'status' => $status,
        ]);
    }
}

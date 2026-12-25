<?php

namespace Tests\Feature\Admin;

use App\Enums\BusinessModule;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\Product;
use App\Models\Review;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Nwidart\Modules\Json;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
class ReviewListProductLinkTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/admin-review-product-link-views';

    private const STUB_LAYOUT = 'layouts/admin/app';

    protected function setUp(): void
    {
        @class_exists(Json::class);
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->stubAdminLayout();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        if (is_file(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php')) {
            unlink(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php');
        }

        parent::tearDown();
    }

    public function test_a_retail_review_links_to_the_retail_product_details(): void
    {
        $review = $this->reviewWithProduct();
        $product = $review->product;

        $response = $this->reviewList(module: BusinessModule::RETAIL, productId: $product->id);

        $this->assertSame(
            route('admin.retail.products.view', [
                'addedBy' => $product->added_by === 'seller' ? 'vendor' : 'in-house',
                'id' => $product->id,
            ]),
            $response->viewData('productViewUrls')[$review->id] ?? null,
        );
    }

    public function test_a_wholesale_review_links_to_the_wholesale_product_details(): void
    {
        if (! businessModuleManager()->isInstalled(BusinessModule::WHOLESALE)) {
            $this->markTestSkipped('Wholesale addon is not installed.');
        }

        $review = $this->reviewWithProduct();
        $review->product->forceFill(['business_module' => BusinessModule::WHOLESALE])->saveQuietly();

        $response = $this->reviewList(module: BusinessModule::WHOLESALE, productId: $review->product_id);
        $url = $response->viewData('productViewUrls')[$review->id] ?? null;

        $this->assertSame(route('admin.wholesale.products.view.overview', ['id' => $review->product_id]), $url);
        $this->assertStringNotContainsString('/retail/', (string) $url);
        $response->assertSee('href="'.$url.'"', false);
    }

    private function reviewWithProduct(): Review
    {
        $review = Review::query()
            ->whereIn('product_id', Product::query()->withoutGlobalScopes()->where('business_module', BusinessModule::RETAIL)->select('id'))
            ->latest('id')
            ->first();

        return $this->requireFixture($review, 'review of a retail product');
    }

    private function reviewList(string $module, int $productId): TestResponse
    {
        $admin = $this->requireFixture(Admin::query()->orderBy('id')->first(), 'admin');

        return $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.people.reviews.list', ['business_module' => $module, 'product_id' => $productId]))
            ->assertOk();
    }

    private function stubAdminLayout(): void
    {
        $path = self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php';

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, "@yield('content')@stack('script')");

        View::getFinder()->prependLocation(self::STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }
}

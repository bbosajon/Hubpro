<?php

namespace Tests\Feature\Security;

use App\Models\Product;
use App\Models\Seller;
use App\Services\New\ProductRetailService;
use App\Utils\RichText;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ProductRichTextTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const LEGACY_ROW = '<p>Visible</p><img src=x onerror=alert(1)><script>alert(1)</script>';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    private const ATTACK = '<p>Hello</p><script>alert(1)</script><img src="https://x.test/a.png" onerror="alert(2)">';

    private const FORMATTED = '<ul><li data-list="bullet">One</li></ul><p><strong>Bold</strong> <a href="https://example.com">link</a></p>';

    #[Test]
    public function service_sanitizes_descriptions_whatever_the_caller(): void
    {
        $data = app(ProductRetailService::class)->sanitizeProductDescriptions(['lang' => ['en'], 'description' => [self::ATTACK]]);

        $this->assertStringNotContainsString('<script', $data['description'][0]);
        $this->assertStringNotContainsString('onerror', $data['description'][0]);
        $this->assertStringContainsString('<p>Hello</p>', $data['description'][0]);
    }

    #[Test]
    public function sanitiser_strips_scripts_and_keeps_formatting(): void
    {
        $html = RichText::clean(self::ATTACK.self::FORMATTED);

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('onerror', $html);
        $this->assertStringContainsString('<strong>Bold</strong>', $html);
        $this->assertSame('', RichText::clean(null));
    }

    #[Test]
    #[DataProvider('editorViews')]
    public function editor_textarea_is_escaped(string $path): void
    {
        $this->assertStringContainsString("{{ \$productDescriptions[\$language] ?? '' }}</textarea>", file_get_contents(base_path($path)));
    }

    public static function editorViews(): array
    {
        return [
            'admin' => ['resources/views/admin-views/product/update/_title-description.blade.php'],
            'vendor' => ['resources/views/vendor-views/product/update/_title-description.blade.php'],
        ];
    }

    public static function seoPartials(): array
    {
        return [
            'default' => ['resources/themes/default/web-views/partials/_productSEOMetaContentData.blade.php'],
            'aster' => ['resources/themes/theme_aster/theme-views/partials/_productSEOMetaContentData.blade.php'],
        ];
    }

    #[Test]
    #[DataProvider('seoPartials')]
    public function seo_meta_content_is_attribute_escaped(string $path): void
    {
        $name = 'theme_test_seo_'.md5($path);
        View::addNamespace($name, dirname(base_path($path)));
        $html = View::make($name.'::'.basename($path, '.blade.php'), [
            'productDetails' => new Product(['name' => 'Phone', 'slug' => 'phone']),
            'metaContentData' => new class(['title' => 'T', 'image_full_url' => ['path' => 'x.png'], 'description' => '"><script>alert(1)</script><b>Good</b> text'])
            {
                public function __construct(private array $values) {}

                public function __get(string $name): mixed
                {
                    return $this->values[$name] ?? null;
                }
            },
        ])->render();

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('content="&quot;&gt;alert(1)Good text"', $html);
    }

    #[Test]
    public function vendor_posting_a_product_through_the_real_route_stores_no_script(): void
    {
        $code = 'XSSPOST'.random_int(1000, 9999);
        $seller = Seller::query()->where('status', 'approved')->firstOrFail();

        $this->actingAs($seller, 'seller')->post('vendor/retail/products/add', [
            'lang' => ['en'],
            'name' => ['Rich text post '.$code],
            'description' => [self::LEGACY_ROW],
            'code' => $code,
            'category_id' => (int) DB::table('categories')->where('position', 0)->value('id'),
            'unit' => 'pc',
            'product_type' => 'physical',
            'unit_price' => 250,
            'discount' => 10,
            'discount_type' => 'flat',
            'current_stock' => 40,
            'minimum_order_qty' => 2,
            'shipping_cost' => 15,
            'existing_thumbnail' => 'def.png',
            'existing_images' => ['def.png'],
            'choice_attributes' => [],
            'tags' => '',
            'tax_ids' => DB::table('taxes')->where('is_active', 1)->where('is_default', 1)->limit(1)->pluck('id')->all(),
        ])->assertSessionHasNoErrors()->assertRedirect();

        $stored = Product::query()->where('code', $code)->firstOrFail();
        $this->assertStringContainsString('<p>Visible</p>', $stored->details);
        $this->assertStringNotContainsString('<script', $stored->details);
        $this->assertStringNotContainsString('onerror', $stored->details);
    }
}

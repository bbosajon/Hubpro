<?php

namespace Tests\Feature\Security;

use App\Utils\RichText;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Modules\Auction\app\Services\New\ProductService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class AuctionRichTextTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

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

    private const ATTACK = '<h2>Title</h2><p><strong>Bold</strong> text</p><script>alert(1)</script><img src="https://x.test/a.png" onerror="alert(2)">';

    private const VIEWS = 'Modules/Auction/resources/views/';

    #[Test]
    public function service_stores_clean_translation_rows_and_keeps_formatting(): void
    {
        $request = FormRequest::create('/x', 'POST', [
            'lang' => ['en', 'bd'],
            'name' => ['Lamp', 'Lamp bd'],
            'description' => [self::ATTACK.'<ul><li data-list="bullet">a</li></ul>', self::ATTACK],
        ]);

        $rows = (new ReflectionMethod(ProductService::class, 'prepareTranslations'))->invoke(app(ProductService::class), $request, 99);
        $descriptions = array_values(array_filter($rows, fn (array $row): bool => $row['key'] === 'description'));

        $this->assertCount(2, $descriptions);

        foreach ($descriptions as $row) {
            $this->assertStringNotContainsString('<script', $row['value']);
            $this->assertStringNotContainsString('onerror', $row['value']);
            $this->assertStringContainsString('<strong>Bold</strong>', $row['value']);
            $this->assertStringContainsString('<h2>Title</h2>', $row['value']);
        }

        $this->assertStringContainsString('<li data-list="bullet">a</li>', $descriptions[0]['value']);
    }

    #[Test]
    public function service_stores_clean_details_and_keeps_null(): void
    {
        $method = new ReflectionMethod(ProductService::class, 'getSanitizedDetails');
        $service = app(ProductService::class);

        $details = $method->invoke($service, self::ATTACK);

        $this->assertStringNotContainsString('<script', $details);
        $this->assertStringNotContainsString('onerror', $details);
        $this->assertStringContainsString('<strong>Bold</strong>', $details);
        $this->assertNull($method->invoke($service, null));
    }

    #[Test]
    public function sanitiser_strips_scripts_and_keeps_quill_formatting(): void
    {
        $html = RichText::clean(self::ATTACK.'<p class="ql-align-center">x</p><ul><li data-list="bullet">a</li></ul>');

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('onerror', $html);
        $this->assertStringContainsString('<strong>Bold</strong>', $html);
        $this->assertStringContainsString('ql-align-center', $html);
        $this->assertStringContainsString('data-list="bullet"', $html);
        $this->assertSame('', RichText::clean(null));
    }

    public static function editorViews(): array
    {
        $files = [
            'vendor-views/auction/products/update/_basic-setup.blade.php',
            'admin-views/auction/products/update/_basic-setup.blade.php',
            'themes/default/web-views/user-profile/_auction-update-product.blade.php',
            'themes/default/web-views/user-profile/_auction-recreate-product.blade.php',
            'themes/theme_aster/web-views/user-profile/_auction-update-product.blade.php',
            'themes/theme_aster/web-views/user-profile/_auction-recreate-product.blade.php',
        ];

        return array_combine($files, array_map(fn ($file) => [self::VIEWS.$file], $files));
    }

    #[Test]
    #[DataProvider('editorViews')]
    public function editor_views_escape_the_textarea(string $path): void
    {
        $source = file_get_contents(base_path($path));

        $this->assertMatchesRegularExpression('/d-none">\{\{ \$descriptionValue \}\}<\/textarea>|display:none;">\{\{ \$descriptionValue \}\}<\/textarea>/', $source);
    }

    #[Test]
    public function textarea_cannot_be_broken_out_of(): void
    {
        $output = Blade::render('<textarea>{{ $value }}</textarea>', ['value' => '</textarea><script>alert(1)</script>']);

        $this->assertStringNotContainsString('<script', $output);
        $this->assertSame(1, substr_count($output, '</textarea>'));
    }
}

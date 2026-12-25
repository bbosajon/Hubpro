<?php

namespace Tests\Feature\Security;

use App\Utils\RichText;
use Modules\Wholesale\app\Services\Product\ProductWholesaleService;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WholesaleProductRichTextTest extends TestCase
{
    private const ATTACK = '<p>Hello</p><script>alert(1)</script><img src="https://x.test/a.png" onerror="alert(2)">';

    private const FORMATTED = '<ul><li data-list="bullet">One</li></ul><p><strong>Bold</strong> <a href="https://example.com">link</a></p>';

    #[Test]
    public function service_sanitizes_descriptions_posted_through_any_path(): void
    {
        $data = app(ProductWholesaleService::class)->sanitizeProductDescriptions(['lang' => ['en'], 'description' => [self::ATTACK]]);

        $this->assertStringNotContainsString('<script', $data['description'][0]);
        $this->assertStringNotContainsString('onerror', $data['description'][0]);
        $this->assertStringContainsString('<p>Hello</p>', $data['description'][0]);
    }

    #[Test]
    public function service_leaves_a_string_description_a_string(): void
    {
        $data = app(ProductWholesaleService::class)->sanitizeProductDescriptions(['description' => '<p>Hello</p>']);

        $this->assertSame('<p>Hello</p>', $data['description']);
    }

    #[Test]
    public function service_leaves_absent_description_absent(): void
    {
        $data = app(ProductWholesaleService::class)->sanitizeProductDescriptions(['lang' => ['en']]);

        $this->assertArrayNotHasKey('description', $data);
    }

    #[Test]
    public function sanitiser_strips_scripts_and_keeps_formatting(): void
    {
        $html = RichText::clean(self::ATTACK.self::FORMATTED);

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('onerror', $html);
        $this->assertStringContainsString('<li data-list="bullet">One</li>', $html);
        $this->assertStringContainsString('<strong>Bold</strong>', $html);
        $this->assertSame('', RichText::clean(null));
    }
}

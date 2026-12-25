<?php

namespace Tests\Unit\AI;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AuctionAiGeneratingBadgeTest extends TestCase
{
    private const BADGE_STYLE_VIEWS = [
        'Modules/Auction/resources/views/admin-views/auction/products/add/index.blade.php',
        'Modules/Auction/resources/views/admin-views/auction/products/update/index.blade.php',
        'Modules/Auction/resources/views/admin-views/auction/products/recreate/index.blade.php',
        'Modules/Auction/resources/views/vendor-views/auction/products/add/index.blade.php',
        'Modules/Auction/resources/views/vendor-views/auction/products/update/index.blade.php',
        'Modules/Auction/resources/views/vendor-views/auction/products/recreate/index.blade.php',
        'Modules/Auction/resources/views/themes/default/web-views/partials/_ai-assistant-sidebar.blade.php',
        'Modules/Auction/resources/views/themes/theme_aster/web-views/partials/_ai-assistant-sidebar.blade.php',
    ];

    private const MESSAGE_PARTIALS = [
        'Modules/Auction/resources/views/admin-views/auction/products/partials/_ai-autofill-messages.blade.php',
        'Modules/Auction/resources/views/vendor-views/auction/products/partials/_ai-autofill-messages.blade.php',
        'Modules/Auction/resources/views/themes/default/web-views/partials/_ai-autofill-messages.blade.php',
        'Modules/Auction/resources/views/themes/theme_aster/web-views/partials/_ai-autofill-messages.blade.php',
    ];

    private const SIDEBAR_SCRIPTS = [
        'public/assets/backend/admin/js/AI/auction/ai-sidebar.js',
        'public/assets/customer/js/ai/auction/ai-sidebar.js',
    ];

    public static function badgeStyleViews(): array
    {
        return array_combine(self::BADGE_STYLE_VIEWS, array_map(fn (string $path): array => [$path], self::BADGE_STYLE_VIEWS));
    }

    public static function messagePartials(): array
    {
        return array_combine(self::MESSAGE_PARTIALS, array_map(fn (string $path): array => [$path], self::MESSAGE_PARTIALS));
    }

    public static function sidebarScripts(): array
    {
        return array_combine(self::SIDEBAR_SCRIPTS, array_map(fn (string $path): array => [$path], self::SIDEBAR_SCRIPTS));
    }

    #[DataProvider('badgeStyleViews')]
    public function test_the_badge_text_is_read_from_an_attribute_not_hard_coded(string $path): void
    {
        $contents = $this->read(path: $path);

        $this->assertStringNotContainsString('AI generating...', $contents);
        $this->assertStringContainsString('content: attr(data-ai-badge);', $contents);
    }

    #[DataProvider('messagePartials')]
    public function test_every_messages_partial_carries_the_translated_badge_text(string $path): void
    {
        $this->assertStringContainsString(
            '<span id="message-auction-ai-generating-badge" data-text="{{ translate(\'AI generating...\') }}"></span>',
            $this->read(path: $path),
        );
    }

    #[DataProvider('sidebarScripts')]
    public function test_every_highlighted_section_gets_the_translated_badge(string $path): void
    {
        $contents = $this->read(path: $path);

        $highlights = substr_count($contents, "addClass('auction-ai-current')");

        $this->assertGreaterThan(0, $highlights);
        $this->assertSame($highlights, substr_count($contents, "addClass('auction-ai-current').attr('data-ai-badge', getAuctionAiMessage('generating-badge'))"));
    }

    private function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3).'/'.$path);
    }
}

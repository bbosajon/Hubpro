<?php

namespace Tests\Unit\AI;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StorefrontAuctionAiScriptMessagesTest extends TestCase
{
    private const SCRIPT_DIRECTORY = 'public/assets/customer/js/ai/auction';

    private const THEMES = ['default', 'theme_aster'];

    private const MOVED_MESSAGES = [
        'Upload & Analyze Image',
        'Generate Product Title',
        'AI Assistant',
        'Generating description',
        'Generating general setup',
        'Generating shipping policy',
        'Generating auction info',
        'Generating SEO section',
        'AI generation completed',
        'Please select an image first',
        'Generating product title',
        'Generating',
        'Failed to analyze image and generate auction title',
        'Re-generate',
        'An unexpected error occurred during image analysis',
        'Generate Product',
        'Please enter a keyword or prompt first',
        'No titles generated',
        'Use',
        'Failed to generate product titles',
        'Auction product name is required to generate auction info',
        'Failed to generate auction info',
        'An unexpected error occurred while generating auction info',
        'Auction product name is required to generate title',
        'Failed to generate auction title',
        'An unexpected error occurred while generating the auction title',
        'Auction product name is required to generate description',
        'Failed to generate auction description',
        'An unexpected error occurred while generating the auction description',
        'Auction product name is required to generate general setup',
        'Failed to generate auction general setup',
        'An unexpected error occurred while generating the auction general setup',
        'Auction product name is required to generate SEO information',
        'Auction product description is required to generate SEO information',
        'Failed to generate SEO information',
        'An unexpected error occurred while generating SEO information',
        'Auction product name is required to generate shipping policy',
        'Failed to generate shipping charge and return policy',
        'An unexpected error occurred while generating the shipping policy',
    ];

    public static function scripts(): array
    {
        $scripts = [];

        foreach (glob(self::basePath(self::SCRIPT_DIRECTORY.'/*.js')) ?: [] as $path) {
            $scripts[basename($path)] = [$path];
        }

        return $scripts;
    }

    #[DataProvider('scripts')]
    public function test_script_hard_codes_none_of_the_moved_messages(string $path): void
    {
        $script = (string) file_get_contents($path);

        foreach (self::MOVED_MESSAGES as $message) {
            $pattern = str_contains($message, ' ')
                ? '/'.preg_quote($message, '/').'/i'
                : '/([\'"`>])'.preg_quote($message, '/').'\.?([\'"`<])/';

            $this->assertDoesNotMatchRegularExpression($pattern, $script, basename($path)." still hard-codes [{$message}]");
        }
    }

    #[DataProvider('scripts')]
    public function test_script_logs_nothing_to_the_console(string $path): void
    {
        $this->assertStringNotContainsString('console.', (string) file_get_contents($path));
    }

    #[DataProvider('scripts')]
    public function test_every_message_the_script_reads_exists_in_both_theme_partials(string $path): void
    {
        preg_match_all("/getAuctionAiMessage\\('([a-z-]+)'\\)/", (string) file_get_contents($path), $matches);

        foreach (self::THEMES as $theme) {
            $partial = (string) file_get_contents(self::basePath(
                'Modules/Auction/resources/views/themes/'.$theme.'/web-views/partials/_ai-autofill-messages.blade.php'
            ));

            foreach (array_unique($matches[1]) as $key) {
                $this->assertMatchesRegularExpression(
                    '/<span id="message-auction-ai-'.preg_quote($key, '/').'" data-text="\{\{ translate\(\'[^\']+\'\) \}\}"><\/span>/',
                    $partial,
                    "{$theme} has no message for [{$key}] used by ".basename($path),
                );
            }
        }
    }

    public function test_both_theme_partials_carry_the_same_messages(): void
    {
        [$default, $aster] = array_map(
            fn (string $theme): string => (string) file_get_contents(self::basePath(
                'Modules/Auction/resources/views/themes/'.$theme.'/web-views/partials/_ai-autofill-messages.blade.php'
            )),
            self::THEMES,
        );

        $this->assertSame($default, $aster);
    }

    private static function basePath(string $path): string
    {
        return dirname(__DIR__, 3).'/'.$path;
    }
}

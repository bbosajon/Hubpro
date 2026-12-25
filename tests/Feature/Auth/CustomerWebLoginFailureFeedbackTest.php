<?php

namespace Tests\Feature\Auth;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CustomerWebLoginFailureFeedbackTest extends TestCase
{
    public static function themes(): array
    {
        return [
            'default' => ['public/assets/front-end/js/custom.js', 'resources/themes/default/layouts/front-end/app.blade.php'],
            'theme_aster' => ['resources/themes/theme_aster/public/assets/js/custom.js', 'resources/themes/theme_aster/theme-views/layouts/partials/_translate-text-for-js.blade.php'],
        ];
    }

    #[DataProvider('themes')]
    public function test_the_login_form_shows_a_refused_or_throttled_login_instead_of_failing_silently(string $script, string $messagesView): void
    {
        $source = (string) file_get_contents(base_path($script));
        $loginHandler = substr($source, (int) strpos($source, 'customer-centralize-login-form'), 1500);

        $this->assertStringContainsString('error: function (xhr)', $loginHandler, $script);
        $this->assertStringContainsString('loginFailureResponseManager(xhr)', $loginHandler, $script);
        $this->assertMatchesRegularExpression('/function loginFailureResponseManager\(xhr\) \{\s+if \(xhr\.status === 429\)/', $source, $script);
        $this->assertStringContainsString('message-too-many-login-attempts', $source, $script);
        $this->assertStringContainsString('id="message-too-many-login-attempts"', (string) file_get_contents(base_path($messagesView)), $messagesView);
    }
}

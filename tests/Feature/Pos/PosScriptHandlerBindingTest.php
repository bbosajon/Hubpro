<?php

namespace Tests\Feature\Pos;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PosScriptHandlerBindingTest extends TestCase
{
    private const ADMIN_SCRIPT = 'public/assets/back-end/js/admin/pos-script.js';

    private const VENDOR_SCRIPT = 'public/assets/back-end/js/vendor/pos-script.js';

    private const SHARED_PANEL_SCRIPT = 'public/assets/back-end/js/custom.js';

    private const BROWSER_FUNCTIONS = ['setTimeout', 'clearTimeout', 'setInterval', 'clearInterval', 'parseFloat', 'parseInt', 'onComplete'];

    private const CART_HANDLER_SELECTORS = [
        '.action-empty-alert-show',
        '.action-clear-cart',
        '.action-new-order',
        '.action-empty-cart',
        '.action-form-submit',
        '.option-buttons input',
        '.pos-paid-amount-element',
        '.action-pos-update-quantity',
        '.remove-from-cart',
    ];

    public static function scripts(): array
    {
        return [
            'admin' => [self::ADMIN_SCRIPT],
            'vendor' => [self::VENDOR_SCRIPT],
        ];
    }

    #[DataProvider('scripts')]
    public function test_cart_handlers_are_delegated_once_instead_of_bound_after_every_cart_refresh(string $script): void
    {
        $source = $this->source(script: $script);

        foreach (self::CART_HANDLER_SELECTORS as $selector) {
            $directBinding = '/\$\(\s*[\'"]'.preg_quote($selector, '/').'[\'"]\s*\)\s*(?:\.off\([^)]*\)\s*)?\.on\(/';
            $this->assertDoesNotMatchRegularExpression($directBinding, $source, $script.' binds '.$selector.' directly');
        }
    }

    #[DataProvider('scripts')]
    public function test_the_new_line_quantity_field_reads_a_value_the_add_to_cart_response_sends(string $script): void
    {
        $source = $this->source(script: $script);

        $this->assertStringNotContainsString('.in-cart-quantity-field").val(data.quantity)', $source);
        $this->assertStringContainsString('.in-cart-quantity-field").val(data.requestQuantity)', $source);
    }

    #[DataProvider('scripts')]
    public function test_every_function_the_script_calls_is_defined(string $script): void
    {
        $source = $this->source(script: $script);
        $definitions = $source.$this->source(script: self::SHARED_PANEL_SCRIPT);
        preg_match_all('/^\s*([A-Za-z_]\w*)\(/m', $source, $matches);

        foreach (array_unique($matches[1]) as $functionName) {
            if (in_array($functionName, self::BROWSER_FUNCTIONS, true)) {
                continue;
            }

            $this->assertMatchesRegularExpression('/function\s+'.$functionName.'\s*\(|(?:const|let|var)\s+'.$functionName.'\s*=/', $definitions, $script.' calls undefined '.$functionName.'()');
        }
    }

    private function source(string $script): string
    {
        return (string) file_get_contents(base_path($script));
    }
}

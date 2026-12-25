<?php

namespace Tests\Feature\Pos;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

class PosQuickViewStockWarningTest extends TestCase
{
    private const HARNESS = <<<'JS'
        const elements = {};
        const element = (selector) => {
            elements[selector] = elements[selector] || { value: null, classes: new Set(), disabled: null };
            const node = elements[selector];
            return {
                val(value) { if (value === undefined) { return node.value; } node.value = String(value); return this; },
                addClass(name) { node.classes.add(name); return this; },
                removeClass(name) { node.classes.delete(name); return this; },
                attr() { return this; },
                toggleClass() { return this; },
                text() { return this; },
                data() { return ''; },
            };
        };
        const $ = (selector) => element(selector);
        let warning = null;
        const productStockMessage = (type) => { warning = type; };
        const buttonDisableOrEnableFunction = (name, isDisabled) => { element('.' + name); elements['.' + name].disabled = isDisabled; };
        const setStockStatusChip = () => {};
        const [stock, requested] = process.argv.slice(-2).map(Number);
        $('.qty-field').val(requested);
        stockStatus(stock, 'qty-plus', 'qty-field');
        console.log(JSON.stringify({ warning, quantity: Number(elements['.qty-field'].value), plusDisabled: elements['.qty-plus'].disabled }));
        JS;

    public static function scripts(): array
    {
        return [
            'admin' => ['public/assets/back-end/js/admin/pos-script.js'],
            'vendor' => ['public/assets/back-end/js/vendor/pos-script.js'],
        ];
    }

    #[DataProvider('scripts')]
    public function test_a_quantity_equal_to_the_stock_shows_no_warning_and_blocks_the_plus_button(string $script): void
    {
        $result = $this->runStockStatus(script: $script, stock: 1, requested: 1);

        $this->assertNull($result['warning']);
        $this->assertSame(1, $result['quantity']);
        $this->assertTrue($result['plusDisabled']);
    }

    #[DataProvider('scripts')]
    public function test_a_quantity_above_the_stock_warns_and_is_capped(string $script): void
    {
        $result = $this->runStockStatus(script: $script, stock: 3, requested: 5);

        $this->assertSame('limited-stock', $result['warning']);
        $this->assertSame(3, $result['quantity']);
    }

    #[DataProvider('scripts')]
    public function test_a_quantity_below_the_stock_keeps_the_plus_button_enabled(string $script): void
    {
        $result = $this->runStockStatus(script: $script, stock: 5, requested: 2);

        $this->assertNull($result['warning']);
        $this->assertFalse($result['plusDisabled']);
    }

    private function runStockStatus(string $script, int $stock, int $requested): array
    {
        $node = (new ExecutableFinder)->find('node');

        if ($node === null) {
            $this->markTestSkipped('Node is not installed.');
        }

        $source = (string) file_get_contents(dirname(__DIR__, 3).'/'.$script);
        $this->assertSame(1, preg_match('/^function stockStatus\(.*?^}/ms', $source, $match), $script.' defines stockStatus()');

        $process = new Process([$node, '-e', $match[0]."\n".self::HARNESS, '--', (string) $stock, (string) $requested]);
        $process->mustRun();

        return json_decode(trim($process->getOutput()), true);
    }
}

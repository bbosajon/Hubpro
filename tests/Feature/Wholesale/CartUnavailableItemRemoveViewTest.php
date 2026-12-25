<?php

namespace Tests\Feature\Wholesale;

use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class CartUnavailableItemRemoveViewTest extends TestCase
{
    use RequiresWholesaleAddon;

    private const THEMES = ['default', 'theme_aster'];

    public function test_an_unavailable_row_offers_a_remove_button_in_both_themes(): void
    {
        foreach (self::THEMES as $theme) {
            $html = view('wholesale::themes.'.$theme.'.orders.partials.cart.cart-item', ['item' => $this->item(isAvailable: false)])->render();

            $this->assertStringContainsString('data-wholesale-cart-remove="unavailable"', $html, $theme);
            $this->assertStringNotContainsString('data-wholesale-cart-quantity-step', $html, $theme);
        }
    }

    public function test_an_available_row_keeps_its_quantity_stepper_in_both_themes(): void
    {
        foreach (self::THEMES as $theme) {
            $html = view('wholesale::themes.'.$theme.'.orders.partials.cart.cart-item', ['item' => $this->item(isAvailable: true)])->render();

            $this->assertStringNotContainsString('data-wholesale-cart-remove="unavailable"', $html, $theme);
            $this->assertStringContainsString('data-wholesale-cart-quantity-step="1"', $html, $theme);
        }
    }

    private function item(bool $isAvailable): array
    {
        return [
            'id' => 1,
            'name' => 'Unavailable probe',
            'url' => 'https://example.test/product',
            'thumbnail_url' => 'https://example.test/image.png',
            'quantity' => 10,
            'minimum_quantity' => 10,
            'maximum_quantity' => null,
            'available_stock' => $isAvailable ? 100 : 0,
            'is_available' => $isAvailable,
            'is_selectable' => $isAvailable,
            'is_checked' => $isAvailable,
            'is_at_minimum_quantity' => true,
            'selection_labels' => [],
            'tier_label' => null,
            'unit_price_label' => '$1.00',
            'discount_per_unit_label' => '$0.00',
            'discounted_unit_price_label' => '$1.00',
            'line_total_label' => '$10.00',
            'message' => $isAvailable ? null : 'This product is no longer available',
        ];
    }
}

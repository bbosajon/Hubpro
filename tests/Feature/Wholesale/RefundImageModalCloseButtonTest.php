<?php

namespace Tests\Feature\Wholesale;

use Tests\Feature\Wholesale\Concerns\RequiresWholesaleAddon;
use Tests\TestCase;

class RefundImageModalCloseButtonTest extends TestCase
{
    use RequiresWholesaleAddon;

    private const PANEL_IMAGE_MODALS = [
        'admin' => [
            'view' => 'wholesale::admin-views.orders.partials.refund._image-modal',
            'close_button' => 'class="btn btn-close p-1 border-0 fs-10"',
        ],
        'vendor' => [
            'view' => 'wholesale::vendor-views.orders.partials.refund._image-modal',
            'close_button' => 'class="btn btn-close close p-1 border-0"',
        ],
    ];

    public function test_each_panel_uses_the_retail_image_preview_close_button(): void
    {
        foreach (self::PANEL_IMAGE_MODALS as $panel => $modal) {
            $html = view($modal['view'], ['refundImages' => ['https://example.test/refund.png']])->render();

            $this->assertStringContainsString('class="modal fade imgViewModal" id="image-modal"', $html, $panel);
            $this->assertStringContainsString($modal['close_button'], $html, $panel);
            $this->assertStringContainsString('btn btn--download icon-btn', $html, $panel);
            $this->assertStringNotContainsString('text-white bg-section2', $html, $panel);
        }
    }
}

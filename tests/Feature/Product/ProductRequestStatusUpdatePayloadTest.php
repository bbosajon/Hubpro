<?php

namespace Tests\Feature\Product;

use App\Enums\BusinessModule;
use App\Events\ProductRequestStatusUpdateEvent;
use App\Listeners\ProductRequestStatusUpdateListener;
use Tests\TestCase;

class ProductRequestStatusUpdatePayloadTest extends TestCase
{
    public function test_payload_without_business_module_property_resolves_to_retail(): void
    {
        $event = $this->unserializeLegacyPayload();

        $this->assertSame(BusinessModule::RETAIL, $event->businessModule());
        $this->assertNull($event->productId);
    }

    public function test_listener_handles_legacy_payload_without_typed_property_error(): void
    {
        $event = $this->unserializeLegacyPayload();

        (new ProductRequestStatusUpdateListener)->handle($event);

        $this->assertSame(BusinessModule::RETAIL, $event->businessModule());
    }

    public function test_explicit_business_module_survives_serialization(): void
    {
        $event = new ProductRequestStatusUpdateEvent(
            key: 'product_request_approved',
            type: 'seller',
            lang: 'en',
            fcmToken: '',
            businessModule: BusinessModule::WHOLESALE,
            productId: 7,
        );

        $restored = unserialize(serialize($event));

        $this->assertSame(BusinessModule::WHOLESALE, $restored->businessModule());
        $this->assertSame(7, $restored->productId);
    }

    private function unserializeLegacyPayload(): ProductRequestStatusUpdateEvent
    {
        $class = ProductRequestStatusUpdateEvent::class;
        $payload = sprintf(
            'O:%d:"%s":4:{s:3:"key";s:24:"product_request_approved";s:4:"type";s:6:"seller";s:4:"lang";s:2:"en";s:8:"fcmToken";s:0:"";}',
            strlen($class),
            $class,
        );

        return unserialize($payload);
    }
}

<?php

namespace Tests\Feature\Security;

use App\Models\DeliveryMan;
use App\Models\Seller;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\TestCase;

class VendorDeliveryManWalletOwnershipTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const WALLET_ROUTES = [
        'vendor.delivery-man.wallet.index',
        'vendor.delivery-man.wallet.order-history',
        'vendor.delivery-man.wallet.earning',
        'vendor.delivery-man.wallet.cash-collect',
    ];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->applyHttpViewSettings();
    }

    public function test_a_vendor_gets_not_found_for_a_delivery_man_of_another_vendor(): void
    {
        $seller = $this->requireFixture(Seller::query()->where('status', 'approved')->orderBy('id')->first(), 'approved seller');
        $otherDeliveryMan = DeliveryMan::query()->where('seller_id', '!=', $seller->id)->orderBy('id')->first();
        $deliveryManId = $otherDeliveryMan?->id ?? (int) DeliveryMan::query()->max('id') + 1000;

        foreach (self::WALLET_ROUTES as $routeName) {
            $this->actingAs($seller, 'seller')
                ->get(route($routeName, ['id' => $deliveryManId]))
                ->assertNotFound();
        }
    }
}

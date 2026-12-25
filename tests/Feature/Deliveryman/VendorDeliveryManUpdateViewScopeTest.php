<?php

namespace Tests\Feature\Deliveryman;

use App\Models\Seller;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Api\Support\InteractsWithWholesaleDeliveryman;
use Tests\TestCase;

class VendorDeliveryManUpdateViewScopeTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleDeliveryman;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
    }

    public function test_a_vendor_opening_another_vendors_delivery_man_edit_page_is_sent_back_to_the_list(): void
    {
        $sellers = Seller::query()->where('status', 'approved')->where('id', '!=', 1)->whereHas('shops')->orderBy('id')->limit(2)->get();
        $this->requireFixture($sellers->count() === 2 ? $sellers : null, 'two approved sellers with a shop');
        $otherVendorsDeliveryMan = $this->createDeliveryMan(overrides: ['seller_id' => $sellers[1]->id]);

        $this->actingAs($sellers[0], 'seller')
            ->get(route('vendor.delivery-man.update', ['id' => $otherVendorsDeliveryMan->id]))
            ->assertRedirect(route('vendor.delivery-man.list'));
    }

    public function test_a_vendor_opens_the_edit_page_of_their_own_delivery_man(): void
    {
        $seller = $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', 1)->whereHas('shops')->orderBy('id')->first(),
            'approved seller with a shop',
        );
        $deliveryMan = $this->createDeliveryMan(overrides: ['seller_id' => $seller->id]);

        $this->actingAs($seller, 'seller')
            ->get(route('vendor.delivery-man.update', ['id' => $deliveryMan->id]))
            ->assertOk()
            ->assertViewHas('deliveryMan', fn ($viewDeliveryMan) => $viewDeliveryMan->id === $deliveryMan->id);
    }
}

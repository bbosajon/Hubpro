<?php

namespace Tests\Feature\Auction;

use App\Models\Admin;
use App\Models\Seller;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Enums\AuctionStatus;
use Modules\Auction\app\Enums\OwnerType;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

class AddressMapTest extends TestCase
{
    use AppliesHttpViewSettings;
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    private const STORED_LATITUDE = 23.8103;

    private const STORED_LONGITUDE = 90.4125;

    private array $languageFiles = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();
        RequestMemo::flush();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->pinBusinessSettings(settings: [
            'map_api_status' => 1,
            'map_api_key' => 'test-key',
            'default_location' => json_encode(['lat' => '21.7679', 'lng' => '78.8718']),
        ]);
        Cache::flush();
        RequestMemo::flush();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[Test]
    public function the_vendor_address_modal_shows_a_map_pinned_on_the_stored_location(): void
    {
        $vendor = $this->approvedVendor();
        $this->applyHttpViewSettings();
        $auction = $this->seedClaimedAuction(ownerType: OwnerType::SELLER, ownerId: $vendor->id);

        $response = $this->actingAs($vendor, 'seller')
            ->withSession(['local' => 'en'])
            ->get(route('vendor.auction.products.view', ['id' => $auction->id]))
            ->assertOk()
            ->assertSee('auction-address-map', false)
            ->assertSee('initAuctionAddressMaps', false);

        $shippingPoint = $response->viewData('addressMapPoints')['shipping'];
        $this->assertTrue($shippingPoint['has_coordinates']);
        $this->assertSame(self::STORED_LATITUDE, $shippingPoint['latitude']);
        $this->assertSame(self::STORED_LONGITUDE, $shippingPoint['longitude']);
    }

    #[Test]
    public function the_admin_address_modal_falls_back_to_the_default_location_without_coordinates(): void
    {
        $admin = $this->firstAdmin();
        $this->applyHttpViewSettings();
        $auction = $this->seedClaimedAuction(ownerType: OwnerType::ADMIN, ownerId: $admin->id, address: [
            'contact_person_name' => 'Robert Downey',
            'phone' => '+8805551112222',
            'country' => 'Bangladesh',
            'city' => 'Dhaka',
            'address' => 'House 297',
        ]);

        $response = $this->actingAs($admin, 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.auction.products.view', ['id' => $auction->id]))
            ->assertOk()
            ->assertSee('auction-address-map', false);

        $shippingPoint = $response->viewData('addressMapPoints')['shipping'];
        $this->assertFalse($shippingPoint['has_coordinates']);
        $this->assertSame(21.7679, $shippingPoint['latitude']);
        $this->assertSame('House 297, Dhaka, Bangladesh', $shippingPoint['search_text']);
    }

    #[Test]
    public function no_map_is_rendered_while_the_map_api_is_off(): void
    {
        $vendor = $this->approvedVendor();
        $this->pinBusinessSetting(type: 'map_api_status', value: 0);
        Cache::flush();
        RequestMemo::flush();
        $this->applyHttpViewSettings();
        $auction = $this->seedClaimedAuction(ownerType: OwnerType::SELLER, ownerId: $vendor->id);

        $this->actingAs($vendor, 'seller')
            ->withSession(['local' => 'en'])
            ->get(route('vendor.auction.products.view', ['id' => $auction->id]))
            ->assertOk()
            ->assertDontSee('auction-address-map-canvas', false)
            ->assertDontSee('initAuctionAddressMaps', false);
    }

    #[Test]
    public function a_vendor_saves_the_location_picked_on_the_map(): void
    {
        $vendor = $this->approvedVendor();
        $auction = $this->seedClaimedAuction(ownerType: OwnerType::SELLER, ownerId: $vendor->id);

        $this->actingAs($vendor, 'seller')
            ->post(route('vendor.auction.products.address-update'), $this->addressPayload($auction->id) + [
                'latitude' => '22.3569',
                'longitude' => '91.7832',
            ])
            ->assertRedirect();

        $stored = $this->storedShippingAddress(auctionId: $auction->id);
        $this->assertEquals(22.3569, $stored['latitude']);
        $this->assertEquals(91.7832, $stored['longitude']);
    }

    #[Test]
    public function an_admin_save_without_a_map_pick_keeps_the_stored_location(): void
    {
        $admin = $this->firstAdmin();
        $auction = $this->seedClaimedAuction(ownerType: OwnerType::ADMIN, ownerId: $admin->id);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.auction.products.address-update'), $this->addressPayload($auction->id))
            ->assertRedirect();

        $stored = $this->storedShippingAddress(auctionId: $auction->id);
        $this->assertEquals(self::STORED_LATITUDE, $stored['latitude']);
        $this->assertEquals(self::STORED_LONGITUDE, $stored['longitude']);
        $this->assertSame('Chattogram', $stored['city']);
    }

    #[Test]
    public function a_location_outside_the_globe_is_refused(): void
    {
        $vendor = $this->approvedVendor();
        $auction = $this->seedClaimedAuction(ownerType: OwnerType::SELLER, ownerId: $vendor->id);

        $this->actingAs($vendor, 'seller')
            ->withSession(['local' => 'en'])
            ->post(route('vendor.auction.products.address-update'), $this->addressPayload($auction->id) + [
                'latitude' => '123.5',
                'longitude' => '91.7832',
            ])
            ->assertSessionHasErrors(['latitude' => 'Please pick a valid location on the map']);

        $this->assertEquals(self::STORED_LATITUDE, $this->storedShippingAddress(auctionId: $auction->id)['latitude']);
    }

    private function seedClaimedAuction(string $ownerType, int $ownerId, ?array $address = null): object
    {
        return $this->seedAuction([
            'owner_type' => $ownerType,
            'owner_id' => $ownerId,
            'start_time' => now()->subDays(3),
            'end_time' => now()->subDays(2),
            'auction_current_status' => AuctionStatus::PURCHASE_COMPLETE,
            'shipping_address_info' => json_encode($address ?? [
                'contact_person_name' => 'Robert Downey',
                'phone' => '+8805551112222',
                'country' => 'Bangladesh',
                'city' => 'Dhaka',
                'zip' => '1216',
                'address' => 'House 297',
                'latitude' => self::STORED_LATITUDE,
                'longitude' => self::STORED_LONGITUDE,
            ]),
        ]);
    }

    private function addressPayload(int $auctionId): array
    {
        return [
            'auction_product_id' => $auctionId,
            'contact_person_name' => 'Robert Downey',
            'phone' => '+8805551112222',
            'country' => 'Bangladesh',
            'city' => 'Chattogram',
            'zip' => '4000',
            'address' => 'Agrabad',
        ];
    }

    private function storedShippingAddress(int $auctionId): array
    {
        return json_decode((string) DB::table('auction_products')->where('id', $auctionId)->value('shipping_address_info'), true);
    }

    private function approvedVendor(): Seller
    {
        return $this->requireFixture(Seller::query()->where('status', 'approved')->orderBy('id')->first(), 'an approved vendor');
    }

    private function firstAdmin(): Admin
    {
        return $this->requireFixture(Admin::query()->orderBy('id')->first(), 'an admin');
    }
}

<?php

namespace Tests\Feature\Deliveryman;

use App\Models\DeliveryMan;
use App\Models\Seller;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorDeliveryManAddJpegTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
        Storage::fake(config('filesystems.storage_default') ?? 'public');
    }

    public function test_vendor_adds_a_delivery_man_with_jpeg_image_and_identity_images(): void
    {
        $seller = $this->approvedSeller();
        $email = 'jpeg-'.Str::random(12).'@example.test';

        $response = $this->actingAs($seller, 'seller')
            ->withSession(['local' => 'en'])
            ->post('/vendor/delivery-man/index', [
                'f_name' => 'Fleet',
                'l_name' => 'Rider',
                'email' => $email,
                'country_code' => '+880',
                'phone' => (string) random_int(1700000000, 1799999999),
                'password' => 'Rider#Pass123',
                'confirm_password' => 'Rider#Pass123',
                'image' => UploadedFile::fake()->image('rider.jpeg'),
                'identity_image' => [
                    UploadedFile::fake()->image('front.jpeg'),
                    UploadedFile::fake()->image('back.jpeg'),
                ],
            ], ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']);

        $response->assertOk();
        $deliveryMan = DeliveryMan::query()->where('email', $email)->firstOrFail();
        $this->assertSame($seller->id, (int) $deliveryMan->seller_id);
        $this->assertCount(2, $deliveryMan->identity_image);
    }

    private function approvedSeller(): Seller
    {
        return $this->requireFixture(
            Seller::query()->where('status', 'approved')->where('id', '!=', self::IN_HOUSE_SELLER_ID)->orderBy('id')->first(),
            'approved seller',
        );
    }
}

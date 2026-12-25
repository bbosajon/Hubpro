<?php

namespace Tests\Feature\Vendor;

use App\Enums\VendorStatus;
use App\Events\VendorRegistrationEvent;
use App\Models\Admin;
use App\Models\Seller;
use App\Services\New\VendorService;
use App\Services\New\VendorWalletService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class AdminVendorStatusAndAddTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const IN_HOUSE_SELLER_ID = 1;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
        Event::fake([VendorRegistrationEvent::class]);
    }

    public static function refusedStatuses(): array
    {
        return [
            'unknown word' => ['hacked'],
            'enum spelling the admin never stores' => ['denied'],
            'pending' => [VendorStatus::PENDING],
            'empty' => [''],
        ];
    }

    #[DataProvider('refusedStatuses')]
    public function test_an_unknown_status_is_refused_and_the_vendor_keeps_its_status(string $status): void
    {
        $seller = $this->approvedSeller();

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.vendors.update-status'), ['id' => $seller->id, 'status' => $status])
            ->assertRedirect()
            ->assertSessionHasErrors('status');

        $this->assertSame(VendorStatus::APPROVED, DB::table('sellers')->where('id', $seller->id)->value('status'));
        Event::assertNotDispatched(VendorRegistrationEvent::class);
    }

    public static function decisions(): array
    {
        return [
            'rejected' => [VendorStatus::REJECTED],
            'suspended' => [VendorStatus::SUSPENDED],
            'approved' => [VendorStatus::APPROVED],
        ];
    }

    #[DataProvider('decisions')]
    public function test_an_admin_decision_is_stored(string $status): void
    {
        $seller = $this->approvedSeller();

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.vendors.update-status'), ['id' => $seller->id, 'status' => $status])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame($status, DB::table('sellers')->where('id', $seller->id)->value('status'));
    }

    public function test_the_status_enum_matches_what_the_admin_stores(): void
    {
        $this->assertSame(VendorService::STATUS_REJECTED, VendorStatus::REJECTED);
        $this->assertSame(
            [VendorService::STATUS_PENDING, VendorService::STATUS_APPROVED, VendorService::STATUS_REJECTED, VendorService::STATUS_SUSPENDED],
            VendorStatus::values(),
        );
        $this->assertNotContains('denied', VendorStatus::values());
    }

    public function test_a_failed_wallet_write_leaves_no_vendor_or_shop_behind(): void
    {
        Storage::fake('public');
        config(['filesystems.storage_default' => 'public']);
        $email = 'atomic-vendor-'.Str::lower(Str::random(10)).'@example.test';
        $phone = '01'.random_int(100000000, 999999999);

        $this->mock(VendorWalletService::class, function ($mock): void {
            $mock->shouldReceive('create')->andThrow(new RuntimeException('wallet write failed'));
        });

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.people.vendors.add'), [
                'f_name' => 'Atomic',
                'l_name' => 'Vendor',
                'phone' => $phone,
                'email' => $email,
                'password' => 'Vendor#Pass123',
                'confirm_password' => 'Vendor#Pass123',
                'shop_name' => 'Atomic shop '.Str::random(6),
                'shop_address' => 'Somewhere',
                'image' => UploadedFile::fake()->image('vendor.png', 20, 20),
                'logo' => UploadedFile::fake()->image('logo.png', 20, 20),
                'banner' => UploadedFile::fake()->image('banner.png', 20, 20),
            ])
            ->assertServerError();

        $this->assertDatabaseMissing('sellers', ['email' => $email]);
        $this->assertDatabaseMissing('shops', ['contact' => $phone]);
    }

    private function approvedSeller(): Seller
    {
        return $this->requireFixture(
            Seller::query()->where('status', VendorStatus::APPROVED)->where('id', '!=', self::IN_HOUSE_SELLER_ID)->orderBy('id')->first(),
            'approved seller',
        );
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
    }
}

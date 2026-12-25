<?php

namespace Tests\Feature\Api\V6;

use App\Models\User;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CustomerAddressCoordinatesTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ADDRESSES_URI = '/api/v6/customer/addresses';

    private bool $validatedKeyPermissions;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        RequestMemo::remember(key: 'web-config:value:delivery_country_restriction', resolver: fn (): int => 0);
        RequestMemo::remember(key: 'web-config:value:delivery_zip_code_area_restriction', resolver: fn (): int => 0);
        $this->validatedKeyPermissions = Passport::$validateKeyPermissions;
        Passport::$validateKeyPermissions = false;
        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = $this->validatedKeyPermissions;
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_an_address_without_a_known_location_is_saved_without_coordinates(): void
    {
        $customer = $this->customer();

        $this->postJson(self::ADDRESSES_URI, $this->addressPayload(), $this->actingAsCustomer($customer))->assertCreated();

        $address = DB::table('shipping_addresses')->where('customer_id', $customer->id)->latest('id')->first();
        $this->assertNull($address->latitude);
        $this->assertNull($address->longitude);
    }

    public function test_a_latitude_without_a_longitude_is_refused(): void
    {
        $this->postJson(self::ADDRESSES_URI, $this->addressPayload() + ['latitude' => 23.8103], $this->actingAsCustomer($this->customer()))
            ->assertStatus(422);
    }

    public function test_an_address_with_a_location_keeps_its_coordinates(): void
    {
        $customer = $this->customer();

        $this->postJson(self::ADDRESSES_URI, $this->addressPayload() + ['latitude' => 23.8103, 'longitude' => 90.4125], $this->actingAsCustomer($customer))->assertCreated();

        $address = DB::table('shipping_addresses')->where('customer_id', $customer->id)->latest('id')->first();
        $this->assertEqualsWithDelta(23.8103, (float) $address->latitude, 0.00001);
        $this->assertEqualsWithDelta(90.4125, (float) $address->longitude, 0.00001);
    }

    private function addressPayload(): array
    {
        return [
            'contact_person_name' => 'Coordinates Customer',
            'address_type' => 'home',
            'address' => 'House 12, Road 5',
            'city' => 'Dhaka',
            'zip' => '1213',
            'country' => 'Bangladesh',
            'phone' => '01'.random_int(100000000, 999999999),
            'is_billing' => 0,
        ];
    }

    private function customer(): User
    {
        $template = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $customer = $template->replicate();
        $customer->forceFill([
            'email' => 'address-coordinates-'.Str::lower(Str::random(12)).'@example.test',
            'phone' => '01'.random_int(100000000, 999999999),
            'referral_code' => Str::upper(Str::random(10)),
            'referred_by' => null,
            'is_active' => 1,
        ])->save();

        return $customer;
    }
}

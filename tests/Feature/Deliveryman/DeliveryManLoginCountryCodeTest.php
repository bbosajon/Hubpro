<?php

namespace Tests\Feature\Deliveryman;

use App\Models\DeliveryMan;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DeliveryManLoginCountryCodeTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const LOGIN_URI = 'api/v6/delivery-man/auth/login';

    private const PASSWORD = 'Rider#Pass123';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
    }

    public function test_the_same_phone_under_two_country_codes_signs_in_the_matching_delivery_man(): void
    {
        $phone = $this->uniquePhone();
        $bangladeshRider = $this->createDeliveryMan(phone: $phone, countryCode: '880');
        $indiaRider = $this->createDeliveryMan(phone: $phone, countryCode: '+91');

        $this->assertLoginIssuesTokenFor(deliveryMan: $indiaRider, payload: ['country_code' => '+91', 'phone' => $phone]);
        $this->assertLoginIssuesTokenFor(deliveryMan: $bangladeshRider, payload: ['country_code' => '+880', 'phone' => $phone]);
        $this->assertLoginIssuesTokenFor(deliveryMan: $indiaRider, payload: ['country_code' => '91', 'phone' => $phone]);
    }

    public function test_a_country_code_that_matches_nobody_is_refused(): void
    {
        $phone = $this->uniquePhone();
        $this->createDeliveryMan(phone: $phone, countryCode: '880');

        $this->postJson(self::LOGIN_URI, ['country_code' => '+1', 'phone' => $phone, 'password' => self::PASSWORD])
            ->assertUnauthorized();
    }

    public function test_existing_logins_keep_working_without_a_country_code_or_with_none_stored(): void
    {
        $withCode = $this->createDeliveryMan(phone: $this->uniquePhone(), countryCode: '880');
        $withoutCode = $this->createDeliveryMan(phone: $this->uniquePhone(), countryCode: null);

        $this->assertLoginIssuesTokenFor(deliveryMan: $withCode, payload: ['phone' => $withCode->phone]);
        $this->assertLoginIssuesTokenFor(deliveryMan: $withoutCode, payload: ['country_code' => '+880', 'phone' => $withoutCode->phone]);
    }

    public function test_a_phone_shared_by_two_delivery_men_needs_the_country_code(): void
    {
        $phone = $this->uniquePhone();
        $this->createDeliveryMan(phone: $phone, countryCode: '880');
        $this->createDeliveryMan(phone: $phone, countryCode: '+91');

        $this->postJson(self::LOGIN_URI, ['phone' => $phone, 'password' => self::PASSWORD])
            ->assertStatus(422)
            ->assertJsonPath('identical_code', 'country_code_required_422');
    }

    private function assertLoginIssuesTokenFor(DeliveryMan $deliveryMan, array $payload): void
    {
        $token = $this->postJson(self::LOGIN_URI, [...$payload, 'password' => self::PASSWORD])
            ->assertOk()
            ->json('content.token');

        $this->assertSame(hash('sha256', $token), DB::table('delivery_men')->where('id', $deliveryMan->id)->value('auth_token'));
    }

    private function createDeliveryMan(string $phone, ?string $countryCode): DeliveryMan
    {
        $deliveryMan = new DeliveryMan;
        $deliveryMan->forceFill([
            'seller_id' => 0,
            'f_name' => 'Country',
            'l_name' => 'Rider',
            'country_code' => $countryCode,
            'phone' => $phone,
            'email' => 'country-rider-'.Str::lower(Str::random(10)).'@example.test',
            'password' => bcrypt(self::PASSWORD),
            'is_active' => 1,
        ])->save();

        return $deliveryMan;
    }

    private function uniquePhone(): string
    {
        return '19'.random_int(10000000, 99999999);
    }
}

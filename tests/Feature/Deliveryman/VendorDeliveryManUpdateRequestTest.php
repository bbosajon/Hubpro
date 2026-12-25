<?php

namespace Tests\Feature\Deliveryman;

use App\Http\Requests\Vendor\DeliveryMan\UpdateRequest;
use App\Models\Seller;
use App\Services\New\DeliveryManService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorDeliveryManUpdateRequestTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const WEB_URI = 'vendor/delivery-man/update/{id}';

    private const API_URI = 'api/v6/seller/delivery-men/{id}';

    private int $sellerId;

    private string $ownEmail;

    private string $otherEmail;

    private int $deliveryManId;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->sellerId = random_int(900000, 999999);
        $this->ownEmail = 'own-'.Str::random(12).'@example.test';
        $this->otherEmail = 'other-'.Str::random(12).'@example.test';
        $this->deliveryManId = $this->insertDeliveryMan(sellerId: $this->sellerId, email: $this->ownEmail);
        $this->insertDeliveryMan(sellerId: $this->sellerId + 1, email: $this->otherEmail);
    }

    public function test_web_update_rejects_an_email_another_delivery_man_holds(): void
    {
        $errors = $this->errors(request: $this->updateRequest(uri: self::WEB_URI, data: $this->profileData(email: $this->otherEmail)));

        $this->assertSame([translate('Email has already been taken')], $errors->get('email'));
    }

    public function test_web_update_accepts_the_delivery_mans_own_email(): void
    {
        $errors = $this->errors(request: $this->updateRequest(uri: self::WEB_URI, data: $this->profileData(email: $this->ownEmail)));

        $this->assertFalse($errors->has('email'));
    }

    public function test_api_update_rejects_an_email_another_delivery_man_holds(): void
    {
        $errors = $this->errors(request: $this->updateRequest(uri: self::API_URI, data: $this->profileData(email: $this->otherEmail)));

        $this->assertSame(['The email has already been taken.'], $errors->get('email'));
    }

    public function test_api_update_accepts_the_delivery_mans_own_email(): void
    {
        $errors = $this->errors(request: $this->updateRequest(uri: self::API_URI, data: $this->profileData(email: $this->ownEmail)));

        $this->assertTrue($errors->isEmpty());
    }

    public function test_api_full_update_with_a_changed_email_validates_every_profile_field(): void
    {
        $seller = (new Seller)->forceFill(['id' => $this->sellerId]);
        $data = $this->profileData(email: 'changed-'.Str::random(12).'@example.test');
        $request = $this->updateRequest(uri: self::API_URI, data: $data, seller: $seller);
        $validator = Validator::make($request->all(), $request->rules(), $request->messages());

        $this->assertFalse($validator->fails());
        $this->assertSame($data, $validator->validated());
    }

    public function test_api_update_with_a_changed_email_still_rejects_a_missing_phone(): void
    {
        $seller = (new Seller)->forceFill(['id' => $this->sellerId]);
        $data = ['phone' => ''] + $this->profileData(email: 'changed-'.Str::random(12).'@example.test');
        $request = $this->updateRequest(uri: self::API_URI, data: $data, seller: $seller);

        $this->assertTrue($this->errors(request: $request)->has('phone'));
    }

    public function test_api_update_with_a_changed_email_still_rejects_an_invalid_email(): void
    {
        $seller = (new Seller)->forceFill(['id' => $this->sellerId]);
        $request = $this->updateRequest(uri: self::API_URI, data: $this->profileData(email: 'not-an-email'), seller: $seller);

        $this->assertTrue($this->errors(request: $request)->has('email'));
    }

    public function test_api_update_with_a_password_keeps_the_profile_rules(): void
    {
        $data = ['password' => 'Secret123!', 'confirm_password' => 'Secret123!'] + $this->profileData(email: $this->ownEmail);
        $request = $this->updateRequest(uri: self::API_URI, data: $data);

        $this->assertSame(['f_name', 'l_name', 'email', 'phone', 'country_code', 'password'], array_keys($request->rules()));
    }

    private function profileData(string $email): array
    {
        return [
            'f_name' => 'Fleet',
            'l_name' => 'Rider',
            'email' => $email,
            'phone' => '01700000000',
            'country_code' => '+880',
        ];
    }

    private function updateRequest(string $uri, array $data, ?Seller $seller = null): UpdateRequest
    {
        $path = str_replace('{id}', (string) $this->deliveryManId, $uri);
        $request = UpdateRequest::createFrom(Request::create($path, 'PUT', $data), new UpdateRequest(app(DeliveryManService::class)));
        $route = (new Route('PUT', $uri, []))->bind($request);
        $request->setRouteResolver(fn (): Route => $route);

        if ($seller !== null) {
            $request->attributes->set('seller', $seller);
        }

        return $request;
    }

    private function errors(UpdateRequest $request): MessageBag
    {
        return Validator::make($request->all(), $request->rules(), $request->messages())->errors();
    }

    private function insertDeliveryMan(int $sellerId, string $email): int
    {
        return DB::table('delivery_men')->insertGetId([
            'seller_id' => $sellerId,
            'f_name' => 'Fleet',
            'l_name' => 'Rider',
            'email' => $email,
            'phone' => (string) random_int(100000000, 999999999),
            'password' => 'x',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

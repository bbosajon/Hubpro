<?php

namespace Tests\Feature\Deliveryman;

use App\Http\Requests\Admin\DeliveryMan\AddRequest as AdminAddRequest;
use App\Http\Requests\Admin\DeliveryMan\UpdateRequest as AdminUpdateRequest;
use App\Http\Requests\Vendor\DeliveryMan\AddRequest as VendorAddRequest;
use App\Http\Requests\Vendor\DeliveryMan\UpdateRequest as VendorUpdateRequest;
use App\Services\New\DeliveryManService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DeliveryManUniquePhoneRequestTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const TAKEN_MESSAGE = 'This phone number is already used by another delivery man with the same country code';

    private string $codedPhone;

    private string $uncodedPhone;

    private int $codedDeliveryManId;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->codedPhone = '17'.random_int(10000000, 99999999);
        $this->uncodedPhone = '16'.random_int(10000000, 99999999);
        $this->codedDeliveryManId = $this->insertDeliveryMan(phone: $this->codedPhone, countryCode: '+880');
        $this->insertDeliveryMan(phone: $this->uncodedPhone, countryCode: null);
    }

    public static function requests(): array
    {
        return [
            'admin add' => [AdminAddRequest::class, 'admin/people/delivery-man/add', true],
            'admin update' => [AdminUpdateRequest::class, 'admin/people/delivery-man/update/{id}', true],
            'vendor add' => [VendorAddRequest::class, 'vendor/delivery-man/add', true],
            'vendor update' => [VendorUpdateRequest::class, 'vendor/delivery-man/update/{id}', true],
            'vendor v6 add' => [VendorAddRequest::class, 'api/v6/seller/delivery-men', false],
            'vendor v6 update' => [VendorUpdateRequest::class, 'api/v6/seller/delivery-men/{id}', false],
        ];
    }

    #[DataProvider('requests')]
    public function test_a_phone_another_delivery_man_holds_under_the_same_country_code_is_refused(string $requestClass, string $uri, bool $isFullNumber): void
    {
        foreach (['880', '+880'] as $countryCode) {
            $errors = $this->phoneErrors(requestClass: $requestClass, uri: $uri, phone: $this->codedPhone, countryCode: $countryCode, isFullNumber: $isFullNumber, editedId: $this->otherDeliveryManId());

            $this->assertSame([translate(self::TAKEN_MESSAGE)], $errors, $countryCode);
        }
    }

    #[DataProvider('requests')]
    public function test_a_phone_another_delivery_man_holds_without_a_country_code_is_refused(string $requestClass, string $uri, bool $isFullNumber): void
    {
        $errors = $this->phoneErrors(requestClass: $requestClass, uri: $uri, phone: $this->uncodedPhone, countryCode: '91', isFullNumber: $isFullNumber, editedId: $this->otherDeliveryManId());

        $this->assertSame([translate(self::TAKEN_MESSAGE)], $errors);
    }

    #[DataProvider('requests')]
    public function test_the_same_phone_under_another_country_code_is_accepted(string $requestClass, string $uri, bool $isFullNumber): void
    {
        $errors = $this->phoneErrors(requestClass: $requestClass, uri: $uri, phone: $this->codedPhone, countryCode: '91', isFullNumber: $isFullNumber, editedId: $this->otherDeliveryManId());

        $this->assertSame([], $errors);
    }

    public function test_an_update_keeps_the_delivery_mans_own_phone(): void
    {
        foreach ([[AdminUpdateRequest::class, 'admin/people/delivery-man/update/{id}', true], [VendorUpdateRequest::class, 'vendor/delivery-man/update/{id}', true], [VendorUpdateRequest::class, 'api/v6/seller/delivery-men/{id}', false]] as [$requestClass, $uri, $isFullNumber]) {
            $errors = $this->phoneErrors(requestClass: $requestClass, uri: $uri, phone: $this->codedPhone, countryCode: '880', isFullNumber: $isFullNumber, editedId: $this->codedDeliveryManId);

            $this->assertSame([], $errors, $uri);
        }
    }

    #[DataProvider('requests')]
    public function test_a_split_of_the_same_full_number_into_another_code_and_phone_is_refused(string $requestClass, string $uri, bool $isFullNumber): void
    {
        $holderPhone = '17'.random_int(10000000, 99999999);
        $this->insertDeliveryMan(phone: $holderPhone, countryCode: '880');
        $shiftedPhone = substr($holderPhone, 1);

        $errors = $this->fieldErrors(
            requestClass: $requestClass,
            uri: $uri,
            rawPhone: $isFullNumber ? '+8801'.$shiftedPhone : $shiftedPhone,
            countryCode: '8801',
            editedId: $this->otherDeliveryManId(),
        );

        $this->assertSame([translate(self::TAKEN_MESSAGE)], $errors['phone'] ?? []);
    }

    #[DataProvider('requests')]
    public function test_formatted_phones_and_country_codes_are_refused(string $requestClass, string $uri, bool $isFullNumber): void
    {
        foreach (['+880 17123-45678', '(017)12345678', '0171234567a'] as $rawPhone) {
            $errors = $this->fieldErrors(requestClass: $requestClass, uri: $uri, rawPhone: $rawPhone, countryCode: '880', editedId: $this->otherDeliveryManId());

            $this->assertContains(translate('Phone number may contain only digits, optionally starting with +'), $errors['phone'] ?? [], $rawPhone);
        }

        foreach (['88012', 'bd', '+-880'] as $countryCode) {
            $errors = $this->fieldErrors(requestClass: $requestClass, uri: $uri, rawPhone: '+8801712345678', countryCode: $countryCode, editedId: $this->otherDeliveryManId());

            $this->assertContains(translate('Country code must be 1 to 4 digits, optionally starting with +'), $errors['country_code'] ?? [], $countryCode);
        }
    }

    public function test_a_v6_full_number_is_checked_and_stored_as_the_local_phone(): void
    {
        foreach ([[VendorAddRequest::class, 'api/v6/seller/delivery-men'], [VendorUpdateRequest::class, 'api/v6/seller/delivery-men/{id}']] as [$requestClass, $uri]) {
            $errors = $this->fieldErrors(requestClass: $requestClass, uri: $uri, rawPhone: '+880'.$this->codedPhone, countryCode: '+880', editedId: $this->otherDeliveryManId());

            $this->assertSame([translate(self::TAKEN_MESSAGE)], $errors['phone'] ?? [], $uri);
        }

        $localPhone = '14'.random_int(10000000, 99999999);
        $created = app(DeliveryManService::class)->create(data: [
            'seller_id' => 0,
            'f_name' => 'Stored',
            'l_name' => 'Rider',
            'email' => 'stored-rider-'.Str::lower(Str::random(10)).'@example.test',
            'country_code' => '880',
            'phone' => '+880'.$localPhone,
            'password' => 'Stored#Pass1234',
        ]);

        $this->assertSame($localPhone, $created->phone);
        $this->assertSame('+880', $created->country_code);
        $this->assertSame('+880'.$localPhone, $created->full_phone);
        $this->assertTrue(app(DeliveryManService::class)->existsWithPhone(phone: $localPhone, countryCode: '880'));
    }

    private function phoneErrors(string $requestClass, string $uri, string $phone, string $countryCode, bool $isFullNumber, int $editedId): array
    {
        return $this->fieldErrors(
            requestClass: $requestClass,
            uri: $uri,
            rawPhone: $isFullNumber ? '+'.ltrim($countryCode, '+').$phone : $phone,
            countryCode: $countryCode,
            editedId: $editedId,
        )['phone'] ?? [];
    }

    private function fieldErrors(string $requestClass, string $uri, string $rawPhone, string $countryCode, int $editedId): array
    {
        $path = str_replace('{id}', (string) $editedId, $uri);
        $data = [
            'f_name' => 'Unique',
            'l_name' => 'Rider',
            'email' => 'unique-rider-'.Str::lower(Str::random(10)).'@example.test',
            'country_code' => $countryCode,
            'phone' => $rawPhone,
        ];

        $request = $requestClass::createFrom(Request::create($path, 'POST', $data), new $requestClass(app(DeliveryManService::class)));
        $route = (new Route('POST', $uri, []))->bind($request);
        $request->setRouteResolver(fn (): Route => $route);

        return Validator::make($request->all(), $request->rules(), $request->messages())->errors()->toArray();
    }

    private function otherDeliveryManId(): int
    {
        return $this->insertDeliveryMan(phone: '15'.random_int(10000000, 99999999), countryCode: '+880');
    }

    private function insertDeliveryMan(string $phone, ?string $countryCode): int
    {
        return DB::table('delivery_men')->insertGetId([
            'seller_id' => 0,
            'f_name' => 'Unique',
            'l_name' => 'Rider',
            'email' => 'unique-owner-'.Str::lower(Str::random(10)).'@example.test',
            'country_code' => $countryCode,
            'phone' => $phone,
            'password' => 'x',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

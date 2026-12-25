<?php

namespace Modules\Courier\Tests\Unit;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Modules\Courier\app\DataTransferObjects\Requests\OrderData;
use Modules\Courier\app\DataTransferObjects\Requests\RecipientData;
use Modules\Courier\CourierProviders\PathaoNepalProvider;
use Modules\Courier\CourierProviders\PathaoProvider;
use Modules\Courier\CourierProviders\RedxProvider;
use Modules\Courier\Tests\CourierTestCase;

class PathaoOrderPayloadTest extends CourierTestCase
{
    public function test_pathao_collects_whole_taka_and_caps_the_parcel_weight(): void
    {
        $pathao = $this->app->make(PathaoProvider::class);

        $this->assertSame('BDT', $pathao->currency());
        $this->assertSame(0, $pathao->codAmountDecimals());
        $this->assertSame(10.0, $pathao->maximumWeight());
        $this->assertSame('BDT', $this->app->make(RedxProvider::class)->currency());
        $this->assertSame('NPR', $this->app->make(PathaoNepalProvider::class)->currency());
        $this->assertSame(0, $this->app->make(PathaoNepalProvider::class)->codAmountDecimals());
    }

    public function test_amount_to_collect_is_sent_as_a_whole_number_rounded_half_up(): void
    {
        $this->fakePathaoOrderEndpoint();

        $result = $this->makeConfiguredPathao(class: PathaoProvider::class)->createOrder($this->order(codAmount: 1234.5, phone: '01712345678'));

        $this->assertSame(1235.0, $result->codAmount);

        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), '/aladdin/api/v1/orders')) {
                return false;
            }

            return $request['amount_to_collect'] === 1235
                && $request['item_quantity'] === 2
                && $request['item_type'] === 2
                && $request['delivery_type'] === 48
                && $request['recipient_city'] === 1
                && $request['recipient_zone'] === 52
                && $request['recipient_area'] === 9035
                && $request['store_id'] === 148126;
        });
    }

    public function test_a_prepaid_order_sends_zero_to_collect(): void
    {
        $this->fakePathaoOrderEndpoint();

        $this->makeConfiguredPathao(class: PathaoProvider::class)->createOrder($this->order(codAmount: 0.0, phone: '01712345678'));

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/aladdin/api/v1/orders') && $request['amount_to_collect'] === 0);
    }

    public function test_a_bangladesh_phone_in_international_form_is_sent_as_the_eleven_digit_local_number(): void
    {
        foreach (['+880 1712-345678', '8801712345678', '008801712345678', '01712345678'] as $phone) {
            $this->fakePathaoOrderEndpoint();

            $this->makeConfiguredPathao(class: PathaoProvider::class)->createOrder($this->order(codAmount: 100.0, phone: $phone));

            Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/aladdin/api/v1/orders') && $request['recipient_phone'] === '01712345678');
        }
    }

    public function test_a_nepal_phone_in_international_form_is_sent_as_the_local_number(): void
    {
        $this->fakePathaoOrderEndpoint();

        $this->makeConfiguredPathao(class: PathaoNepalProvider::class)->createOrder($this->order(codAmount: 100.0, phone: '+977 9812345678'));

        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/aladdin/api/v1/orders') && $request['recipient_phone'] === '9812345678');
    }

    private function order(float $codAmount, string $phone): OrderData
    {
        return new OrderData(
            hostOrderReference: '100045',
            providerStoreId: '148126',
            recipient: new RecipientData(
                name: 'Customer',
                phone: $phone,
                address: 'House 1, Road 2, Dhanmondi, Dhaka',
                cityId: '1',
                zoneId: '52',
                areaId: '9035',
            ),
            codAmount: $codAmount,
            weight: 0.5,
            quantity: 2,
        );
    }

    private function makeConfiguredPathao(string $class): PathaoProvider
    {
        $pathao = $this->app->make($class);
        $pathao->setCredentials([
            'client_id' => 'payload-client',
            'client_secret' => 'secret',
            'username' => 'merchant',
            'password' => 'password',
            'store_id' => '1',
        ]);
        $pathao->setEnvironment('sandbox');

        return $pathao;
    }

    private function fakePathaoOrderEndpoint(): void
    {
        Cache::flush();
        Http::fake([
            '*/issue-token' => Http::response(['access_token' => 'pathao-token', 'expires_in' => 3000], 200),
            '*/aladdin/api/v1/orders' => Http::response(['data' => ['consignment_id' => 'DL121224', 'merchant_order_id' => '100045', 'order_status' => 'Pending', 'delivery_fee' => 60]], 200),
        ]);
    }
}

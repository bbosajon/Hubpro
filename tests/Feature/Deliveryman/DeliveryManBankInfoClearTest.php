<?php

namespace Tests\Feature\Deliveryman;

use App\Models\DeliveryMan;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Api\Support\InteractsWithWholesaleDeliveryman;
use Tests\TestCase;

class DeliveryManBankInfoClearTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use InteractsWithWholesaleDeliveryman;

    private const BANK_INFO_URI = 'api/v6/delivery-man/bank-info';

    private const BANK_DETAILS = [
        'bank_name' => 'Rider Bank',
        'branch' => 'Main Branch',
        'account_no' => '00112233',
        'holder_name' => 'Rider Holder',
    ];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
    }

    public function test_an_empty_branch_clears_the_column_and_keeps_the_other_details(): void
    {
        $deliveryMan = $this->createDeliveryMan(overrides: self::BANK_DETAILS);

        $this->putJson(self::BANK_INFO_URI, ['branch' => ''], $this->deliveryManHeaders($deliveryMan))
            ->assertOk()
            ->assertJsonPath('identical_code', 'bank_information_updated_200');

        $stored = DeliveryMan::query()->findOrFail($deliveryMan->id);
        $this->assertNull($stored->branch);
        $this->assertSame(self::BANK_DETAILS['bank_name'], $stored->bank_name);
        $this->assertSame(self::BANK_DETAILS['account_no'], $stored->account_no);
        $this->assertSame(self::BANK_DETAILS['holder_name'], $stored->holder_name);
    }

    public function test_every_bank_detail_sent_null_is_cleared(): void
    {
        $deliveryMan = $this->createDeliveryMan(overrides: self::BANK_DETAILS);

        $this->putJson(self::BANK_INFO_URI, array_fill_keys(array_keys(self::BANK_DETAILS), null), $this->deliveryManHeaders($deliveryMan))
            ->assertOk();

        $stored = DeliveryMan::query()->findOrFail($deliveryMan->id);
        foreach (array_keys(self::BANK_DETAILS) as $column) {
            $this->assertNull($stored->{$column}, $column);
        }
    }

    public function test_bank_info_never_writes_a_field_outside_the_bank_details(): void
    {
        $deliveryMan = $this->createDeliveryMan(overrides: self::BANK_DETAILS);

        $this->putJson(self::BANK_INFO_URI, ['holder_name' => 'New Holder', 'f_name' => 'Changed'], $this->deliveryManHeaders($deliveryMan))
            ->assertOk();

        $stored = DeliveryMan::query()->findOrFail($deliveryMan->id);
        $this->assertSame('New Holder', $stored->holder_name);
        $this->assertSame($deliveryMan->f_name, $stored->f_name);
        $this->assertSame(self::BANK_DETAILS['branch'], $stored->branch);
    }
}

<?php

namespace Tests\Feature\Auction;

use App\Models\Admin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Services\New\EntryFee\EntryFeeService;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Contract\Auction\Concerns\RequiresAuctionAddon;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\TestCase;

class EntryFeePaymentViewTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use RequiresAuctionAddon;
    use SeedsAuctions;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    #[Test]
    public function a_row_opens_under_the_list_it_belongs_to(): void
    {
        [$offlineId, $digitalId] = $this->seedParticipants();

        $this->viewAs(method: EntryFeeService::LIST_METHOD_OFFLINE, id: $offlineId)->assertOk();
        $this->viewAs(method: EntryFeeService::LIST_METHOD_DIGITAL, id: $digitalId)->assertOk();
    }

    #[Test]
    public function an_unknown_method_answers_not_found(): void
    {
        [$offlineId] = $this->seedParticipants();

        $this->viewAs(method: 'foo', id: $offlineId)->assertNotFound();
    }

    #[Test]
    public function an_id_from_the_other_list_answers_not_found(): void
    {
        [$offlineId, $digitalId] = $this->seedParticipants();

        $this->viewAs(method: EntryFeeService::LIST_METHOD_DIGITAL, id: $offlineId)->assertNotFound();
        $this->viewAs(method: EntryFeeService::LIST_METHOD_OFFLINE, id: $digitalId)->assertNotFound();
    }

    #[Test]
    public function a_missing_or_non_numeric_id_answers_not_found(): void
    {
        $this->viewAs(method: EntryFeeService::LIST_METHOD_OFFLINE, id: '999999999')->assertNotFound();
        $this->viewAs(method: EntryFeeService::LIST_METHOD_OFFLINE, id: 'abc')->assertNotFound();
    }

    private function viewAs(string $method, int|string $id)
    {
        $admin = Admin::query()->orderBy('id')->first();

        if ($admin === null) {
            $this->markTestSkipped('The test database has no admin.');
        }

        return $this->actingAs($admin, 'admin')->get(route('admin.auction.entry-fee-payments.view', ['method' => $method, 'id' => $id]));
    }

    private function seedParticipants(): array
    {
        return [
            $this->seedParticipant(auctionId: $this->seedAuction()->id, paymentMethod: EntryFeeService::METHOD_OFFLINE),
            $this->seedParticipant(auctionId: $this->seedAuction()->id, paymentMethod: 'ssl_commerz'),
        ];
    }

    private function seedParticipant(int $auctionId, string $paymentMethod): int
    {
        $transactionId = DB::table('auction_transactions')->insertGetId([
            'transaction_id' => 'EFV'.uniqid(),
            'auction_product_id' => $auctionId,
            'user_id' => 1,
            'type' => 'entry_fee',
            'amount' => 10,
            'payment_method' => $paymentMethod,
            'payment_status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DB::table('auction_participants')->insertGetId([
            'auction_product_id' => $auctionId,
            'user_id' => 1,
            'entry_fee_paid_status' => 0,
            'entry_fee_paid_amount' => 10,
            'entry_fee_payment_method' => $paymentMethod,
            'entry_fee_payment_status' => 'pending',
            'transaction_id' => $transactionId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

<?php

namespace Tests\Unit\Ledger;

use App\Listeners\CourierCodRemittedListener;
use App\Services\New\Ledger\LedgerPostingService;
use Mockery;
use Modules\Courier\app\Events\ShipmentCodRemitted;
use Tests\TestCase;

class CourierCodRemittedListenerTest extends TestCase
{
    public function test_a_remittance_posts_the_cash_received_from_the_courier(): void
    {
        $postingService = Mockery::mock(LedgerPostingService::class);
        $postingService->shouldReceive('postCourierCodRemitted')->once()->with(Mockery::on(fn (array $remittance): bool => $remittance === [
            'order_id' => '100045',
            'consignment_id' => 'CN-1',
            'amount' => '230',
            'business_module' => 'retail',
            'remitted_at' => '2026-10-20 10:00:00',
        ]))->andReturn(LedgerPostingService::RESULT_POSTED);

        (new CourierCodRemittedListener(ledgerPostingService: $postingService))->handle(new ShipmentCodRemitted(
            consignmentId: 'CN-1',
            amount: 230.0,
            remittedAt: '2026-10-20 10:00:00',
            hostOrderReference: '100045',
            businessModule: 'retail',
        ));
    }

    public function test_a_remittance_without_an_order_posts_nothing(): void
    {
        $postingService = Mockery::mock(LedgerPostingService::class);
        $postingService->shouldNotReceive('postCourierCodRemitted');

        (new CourierCodRemittedListener(ledgerPostingService: $postingService))->handle(new ShipmentCodRemitted(
            consignmentId: 'CN-2',
            amount: 230.0,
            remittedAt: '2026-10-20 10:00:00',
        ));
    }
}

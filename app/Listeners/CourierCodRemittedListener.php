<?php

namespace App\Listeners;

use App\Services\New\Ledger\LedgerPostingService;
use Modules\Courier\app\Events\ShipmentCodRemitted;

class CourierCodRemittedListener
{
    public function __construct(private readonly LedgerPostingService $ledgerPostingService) {}

    public function handle(ShipmentCodRemitted $event): void
    {
        if ($event->hostOrderReference === null || $event->amount <= 0) {
            return;
        }

        $this->ledgerPostingService->postCourierCodRemitted(remittance: [
            'order_id' => $event->hostOrderReference,
            'consignment_id' => $event->consignmentId,
            'amount' => (string) $event->amount,
            'business_module' => $event->businessModule,
            'remitted_at' => $event->remittedAt,
        ]);
    }
}

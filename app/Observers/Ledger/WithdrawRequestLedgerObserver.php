<?php

namespace App\Observers\Ledger;

use App\Enums\LedgerAccount;
use App\Models\WithdrawRequest;
use App\Services\New\Ledger\LedgerPostingService;
use App\Services\New\WithdrawRequestService;
use Illuminate\Database\Eloquent\Model;

class WithdrawRequestLedgerObserver extends LedgerObserver
{
    public const OUTBOX_EVENT_PAYOUT = 'payout';

    public const OUTBOX_EVENT_PAYOUT_REVERSAL = 'payout.reversal';

    public function __construct(
        private readonly LedgerPostingService $ledgerPostingService,
        private readonly WithdrawRequestService $withdrawRequestService,
    ) {}

    public function created(WithdrawRequest $request): void
    {
        $this->postRequest(request: $request);
    }

    public function updated(WithdrawRequest $request): void
    {
        $this->postRequest(request: $request);
    }

    public function deleted(WithdrawRequest $request): void
    {
        $this->postLive(event: self::OUTBOX_EVENT_PAYOUT_REVERSAL, sourceId: $request->id);
    }

    public function recordOutboxEvent(string $event, string $sourceId, array $payload): array
    {
        if ($event === self::OUTBOX_EVENT_PAYOUT_REVERSAL) {
            return $this->attempt(
                domain: 'payout',
                subject: 'withdraw_request #'.$sourceId,
                post: fn (): string => $this->ledgerPostingService->reversePayoutRequest(withdrawRequestId: (int) $sourceId, reason: 'withdraw request closed'),
            );
        }

        $fresh = $this->withdrawRequestService->find(id: $sourceId, relations: []);

        return $fresh === null ? [] : $this->recordPayout(request: $fresh, origin: LedgerPostingService::ORIGIN_LIVE);
    }

    public function recordPayout(Model $request, string $origin): array
    {
        $isSeller = empty($request->delivery_man_id) && ! empty($request->seller_id);

        return $this->attempt(domain: 'payout', subject: 'withdraw_request #'.$request->id, post: fn (): array => $this->ledgerPostingService->postPayout(payout: [
            'id' => $request->id,
            'party_type' => $isSeller ? LedgerAccount::PARTY_SELLER : LedgerAccount::PARTY_DELIVERY_MAN,
            'party_id' => $isSeller ? $request->seller_id : $request->delivery_man_id,
            'amount' => (string) (float) $request->amount,
            'status' => (int) $request->approved,
            'requested_at' => (string) $request->created_at,
            'decided_at' => (string) $request->updated_at,
        ], origin: $origin));
    }

    private function postRequest(WithdrawRequest $request): void
    {
        $this->postLive(event: self::OUTBOX_EVENT_PAYOUT, sourceId: $request->id);
    }
}

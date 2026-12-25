<?php

namespace Tests\Feature\Deliveryman;

use App\Models\DeliveryMan;
use App\Models\WithdrawRequest;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WithdrawDetailsActionsTest extends TestCase
{
    public static function panels(): array
    {
        return [
            'admin panel' => ['admin-views.delivery-man.withdraw._details'],
            'vendor panel' => ['vendor-views.delivery-man.withdraw._details'],
        ];
    }

    #[Test]
    #[DataProvider('panels')]
    public function a_pending_withdraw_shows_deny_and_approve_side_by_side_in_one_row(string $view): void
    {
        $html = view($view, ['details' => $this->pendingWithdraw()])->render();

        $this->assertMatchesRegularExpression(
            '/<div class="withdraw-details">\s*<div class="d-flex flex-wrap justify-content-center gap-3">\s*<button[^>]*data-id="denial-note"[^>]*>.*?<\/button>\s*<button[^>]*data-id="approval-note"/s',
            $html,
        );
        $this->assertDoesNotMatchRegularExpression('/open-note mx-2/', $html);
    }

    private function pendingWithdraw(): WithdrawRequest
    {
        $withdraw = new WithdrawRequest;
        $withdraw->forceFill([
            'id' => 1,
            'amount' => 20,
            'approved' => 0,
            'transaction_note' => null,
            'created_at' => Carbon::parse('2026-11-22 12:20:16'),
        ]);
        $withdraw->setRelation('deliveryMan', (new DeliveryMan)->forceFill([
            'f_name' => 'Will',
            'l_name' => 'Smith',
            'email' => 'willsmith@example.com',
            'phone' => '1122334455',
        ]));

        return $withdraw;
    }
}

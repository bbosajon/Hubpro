<?php

namespace Tests\Unit\Ledger;

use App\Enums\LedgerAccount;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BalanceEffectTest extends TestCase
{
    public static function effects(): array
    {
        return [
            'credit to a wallet the platform owes raises it' => ['liability', 0, 100, 100.0],
            'debit to a wallet the platform owes lowers it' => ['liability', 100, 0, -100.0],
            'debit to cash a vendor holds raises it' => ['asset', 50, 0, 50.0],
            'credit to cash a deliveryman holds lowers it' => ['asset', 0, 50, -50.0],
            'credit to commission is platform earning' => ['revenue', 0, 0.9, 0.9],
            'debit to a cost account raises the platform cost' => ['expense', 10, 0, 10.0],
            'credit to opening equity raises it' => ['equity', 0, 30, 30.0],
        ];
    }

    #[DataProvider('effects')]
    public function test_each_line_is_read_as_its_balance_going_up_or_down(string $accountType, float $debit, float $credit, float $expected): void
    {
        $this->assertSame($expected, LedgerAccount::balanceEffect(accountType: $accountType, debit: $debit, credit: $credit));
    }
}

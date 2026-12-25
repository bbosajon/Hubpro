<?php

namespace Tests\Unit\Ledger;

use Alimrun\Ledger\Models\Journal;
use App\Enums\LedgerAccount;
use App\Services\New\Ledger\LedgerPostingService;
use PHPUnit\Framework\TestCase;

class ReconciliationAlignmentOrderTest extends TestCase
{
    public function test_a_cash_difference_on_one_account_is_aligned_in_the_first_pass(): void
    {
        $issue = (object) ['accounts' => LedgerAccount::CASH_HELD_BY_VENDORS];

        $this->assertTrue((new LedgerPostingService(journal: new Journal))->isSingleAccountIssue(issue: $issue));
    }

    public function test_an_earning_difference_spanning_owed_and_held_cash_waits_for_the_second_pass(): void
    {
        $issue = (object) ['accounts' => LedgerAccount::PAYABLE_TO_VENDORS.','.LedgerAccount::CASH_HELD_BY_VENDORS];

        $this->assertFalse((new LedgerPostingService(journal: new Journal))->isSingleAccountIssue(issue: $issue));
    }
}

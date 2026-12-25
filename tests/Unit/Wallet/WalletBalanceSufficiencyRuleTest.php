<?php

namespace Tests\Unit\Wallet;

use App\Models\User;
use App\Services\New\CustomerService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class WalletBalanceSufficiencyRuleTest extends TestCase
{
    public static function balances(): array
    {
        return [
            'balance equals the total' => [100.0, 100.0, true],
            'balance equals a total summed from parts' => [0.3, 0.1 + 0.2, true],
            'balance above the total' => [150.25, 100.0, true],
            'balance a cent short' => [99.99, 100.0, false],
            'empty wallet' => [0.0, 10.0, false],
        ];
    }

    #[DataProvider('balances')]
    public function test_the_wallet_covers_the_payable_amount_only_when_the_balance_reaches_it(float $walletBalance, float $payableAmount, bool $isSufficient): void
    {
        $customerService = new CustomerService(new User);

        $this->assertSame($isSufficient, $customerService->isWalletBalanceSufficient(walletBalance: $walletBalance, payableAmount: $payableAmount));
    }
}

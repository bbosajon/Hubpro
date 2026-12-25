<?php

namespace App\Console\Commands;

use App\Services\New\AddFundBonusCategoryService;
use Illuminate\Console\Command;

class ExpireWalletBonuses extends Command
{
    protected $signature = 'wallet:expire-bonuses';

    protected $description = 'Turn off wallet top-up bonuses whose end time has passed';

    public function handle(AddFundBonusCategoryService $addFundBonusCategoryService): int
    {
        $expiredCount = $addFundBonusCategoryService->expireEndedBonuses();

        $this->info("Turned off {$expiredCount} ended wallet bonuses.");

        return self::SUCCESS;
    }
}

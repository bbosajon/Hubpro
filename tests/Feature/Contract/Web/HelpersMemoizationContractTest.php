<?php

namespace Tests\Feature\Contract\Web;

use App\Services\Cache\AppCache;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\ContractTestCase;

class HelpersMemoizationContractTest extends ContractTestCase
{
    private const REPEAT = 50;

    #[Test]
    public function memoization_collapses_repeated_helper_queries_per_surface(): void
    {
        $surfaces = [
            'WEB-HOMEPAGE' => fn () => [
                exchangeRate('USD'),
                Helpers::getCurrencyById(getWebConfig(name: 'system_default_currency')),
            ],
            'PRODUCT-LISTING' => fn () => [
                exchangeRate('USD'),
                Helpers::pagination_limit(),
                Helpers::getCurrencyById(getWebConfig(name: 'system_default_currency')),
            ],
            'USER-API-HOME' => fn () => [
                Helpers::getCurrencyByCode('USD'),
                getCurrencyCode(type: 'default'),
                Helpers::getCurrencyById(getWebConfig(name: 'system_default_currency')),
            ],
        ];

        foreach ($surfaces as $label => $callMix) {
            $before = $this->countQueries(fn () => $this->repeat($callMix, resetEachCall: true));
            $after = $this->countQueries(fn () => $this->repeat($callMix, resetEachCall: false));

            fwrite(STDERR, "\n[MEMO][{$label}] {$this->summary($before)} => {$this->summary($after)} "
                .'(over '.self::REPEAT." render iterations)\n");
            $this->assertLessThan(
                $before,
                $after,
                "{$label}: memoization did not reduce query count."
            );
            $this->assertLessThanOrEqual(
                8,
                $after,
                "{$label}: memoized query count grew with iterations — memo not holding."
            );
        }
    }

    private function repeat(callable $callMix, bool $resetEachCall): void
    {
        for ($i = 0; $i < self::REPEAT; $i++) {
            if ($resetEachCall) {
                RequestMemo::flush();
                AppCache::forgetAll();
            }
            $callMix();
        }
    }

    private function countQueries(callable $work): int
    {
        RequestMemo::flush();
        AppCache::forgetAll();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function summary(int $queries): string
    {
        return "{$queries} queries";
    }
}

<?php

namespace Tests\Feature\Admin;

use App\Http\Requests\Admin\Setting\Business\UpdateRequest;
use App\Services\Cache\AppCache;
use App\Services\New\CurrencyService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class DefaultCurrencyValidationTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_only_an_active_currency_can_become_the_default(): void
    {
        $activeId = (int) DB::table('currencies')->insertGetId(['name' => 'Active test', 'symbol' => 'A$', 'code' => 'QAA', 'exchange_rate' => 1, 'status' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $inactiveId = (int) DB::table('currencies')->insertGetId(['name' => 'Inactive test', 'symbol' => 'I$', 'code' => 'QAI', 'exchange_rate' => 1, 'status' => 0, 'created_at' => now(), 'updated_at' => now()]);
        AppCache::forgetAll();
        RequestMemo::flush();

        $request = new UpdateRequest(currencyService: app(CurrencyService::class));
        $request->initialize();
        $rules = ['currency_id' => $request->rules()['currency_id']];

        $this->assertTrue(Validator::make(['currency_id' => $activeId], $rules)->passes());
        $this->assertTrue(Validator::make(['currency_id' => $inactiveId], $rules)->fails());
        $this->assertTrue(Validator::make(['currency_id' => ''], $rules)->fails());
    }
}

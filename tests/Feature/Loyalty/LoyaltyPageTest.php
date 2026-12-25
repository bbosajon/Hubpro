<?php

namespace Tests\Feature\Loyalty;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Http\Requests\Customer\Wallet\LoyaltyPointListRequest;
use App\Models\User;
use App\Services\New\LoyaltyPointTransactionService;
use App\Utils\Helpers;
use App\Utils\RequestMemo;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class LoyaltyPageTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const ENVIRONMENT_KEYS = ['DB_CONNECTION', 'DB_TEST_DATABASE', 'APP_URL', 'APP_DEBUG', 'MAIL_MAILER'];

    /**
     * @var array<string, array{server: mixed, env: mixed}>
     */
    private array $environmentBackup = [];

    protected function setUp(): void
    {
        foreach (self::ENVIRONMENT_KEYS as $key) {
            $this->environmentBackup[$key] = [
                'server' => $_SERVER[$key] ?? null,
                'env' => $_ENV[$key] ?? null,
            ];
        }

        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();
        $this->rememberLanguageFiles();
        $this->bootActiveTheme();
        $this->bootStorefrontViewData();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();

        foreach ($this->environmentBackup as $key => $values) {
            foreach (['server' => &$_SERVER, 'env' => &$_ENV] as $bucket => &$target) {
                if ($values[$bucket] === null) {
                    unset($target[$key]);
                } else {
                    $target[$key] = $values[$bucket];
                }
            }
        }
    }

    public function test_rules_build_without_error_and_whitelist_the_loyalty_transaction_types(): void
    {
        $rules = LoyaltyPointListRequest::create(uri: '/customer/loyalty', method: 'GET')->rules();

        foreach (['all', LoyaltyPointTransactionService::TRANSACTION_TYPE_ORDER_PLACE, LoyaltyPointTransactionService::TRANSACTION_TYPE_POINT_TO_WALLET, LoyaltyPointTransactionService::TRANSACTION_TYPE_REFUND_ORDER] as $type) {
            $this->assertTrue(Validator::make(['type' => $type], $rules)->passes(), $type);
        }

        $this->assertTrue(Validator::make([], $rules)->passes());
        $this->assertTrue(Validator::make(['type' => 'not_a_type'], $rules)->fails());
        $this->assertTrue(Validator::make(['type' => ['order_place']], $rules)->fails());
    }

    public function test_loyalty_page_renders_without_a_type(): void
    {
        $this->assertLoyaltyPageResponse(response: $this->actingAs($this->customer(), 'customer')->get(route('loyalty')));
    }

    #[DataProvider('validTypes')]
    public function test_loyalty_page_renders_for_every_selectable_type(string $type): void
    {
        $this->assertLoyaltyPageResponse(response: $this->actingAs($this->customer(), 'customer')->get(route('loyalty', ['type' => $type])));
    }

    public function test_loyalty_page_rejects_an_invalid_type_with_a_validation_error_not_a_server_error(): void
    {
        $response = $this->actingAs($this->customer(), 'customer')->get(route('loyalty', ['type' => 'not_a_type']));

        $this->assertLessThan(500, $response->getStatusCode());
        $response->assertRedirect();
        $response->assertSessionHasErrors('type');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function validTypes(): array
    {
        return [
            'all' => ['all'],
            'order place' => [LoyaltyPointTransactionService::TRANSACTION_TYPE_ORDER_PLACE],
            'point to wallet' => [LoyaltyPointTransactionService::TRANSACTION_TYPE_POINT_TO_WALLET],
            'refund order' => [LoyaltyPointTransactionService::TRANSACTION_TYPE_REFUND_ORDER],
        ];
    }

    private function assertLoyaltyPageResponse(TestResponse $response): void
    {
        $response->assertSessionHasNoErrors();

        if ((int) getWebConfig(name: 'loyalty_point_status') === 1) {
            $response->assertOk();

            return;
        }

        $response->assertRedirect(route('home'));
    }

    private function customer(): User
    {
        return $this->requireFixture(User::query()->where('id', '>', 0)->where('is_active', 1)->orderBy('id')->first(), 'active customer');
    }

    private function bootStorefrontViewData(): void
    {
        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    private function bootActiveTheme(): void
    {
        $themePath = base_path('resources/themes/'.config('app.theme'));

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);
    }
}

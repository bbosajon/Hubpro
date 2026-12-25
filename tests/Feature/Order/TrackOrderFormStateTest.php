<?php

namespace Tests\Feature\Order;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Utils\Helpers;
use App\View\Composers\WebConfigComposer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class TrackOrderFormStateTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const UNKNOWN_ORDER_ID = '999999901';

    private const WRONG_PHONE = '01999999999';

    private const TRACKING_FORMS = [
        'resources/themes/default/web-views/order/tracking-page.blade.php',
        'resources/themes/default/web-views/order/tracking.blade.php',
        'resources/themes/theme_aster/theme-views/order/tracking-page.blade.php',
    ];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_failed_lookup_returns_to_the_form_with_the_typed_order_id_and_phone(): void
    {
        $this->bootAsterTheme();

        $redirect = $this->get(route('track-order.result', ['order_id' => self::UNKNOWN_ORDER_ID, 'phone_number' => self::WRONG_PHONE]));

        $redirect->assertRedirect(route('track-order.index', ['order_id' => self::UNKNOWN_ORDER_ID, 'phone_number' => self::WRONG_PHONE]));

        $page = $this->get($redirect->headers->get('Location'));

        $this->assertSame(self::UNKNOWN_ORDER_ID, $page->viewData('typedOrderId'));
        $this->assertSame(self::WRONG_PHONE, $page->viewData('typedPhoneNumber'));
    }

    public function test_a_list_in_the_tracking_query_is_refused_without_a_server_error(): void
    {
        $this->withSession(['local' => 'en'])
            ->get(route('track-order.index').'?order_id[]=1&phone_number[]=2')
            ->assertRedirect(route('track-order.index'))
            ->assertSessionHasErrors([
                'order_id' => translate('Enter a valid order ID'),
                'phone_number' => translate('Enter a valid phone number'),
            ]);
    }

    public function test_an_overlong_order_id_in_the_tracking_query_is_refused(): void
    {
        $this->withSession(['local' => 'en'])
            ->get(route('track-order.index', ['order_id' => str_repeat('9', 21)]))
            ->assertRedirect(route('track-order.index'))
            ->assertSessionHasErrors(['order_id' => translate('Enter a valid order ID')]);
    }

    public function test_every_tracking_form_fills_the_typed_values_and_sends_no_csrf_token_in_the_query(): void
    {
        foreach (self::TRACKING_FORMS as $path) {
            $source = (string) file_get_contents(base_path($path));

            $this->assertMatchesRegularExpression('/method="get"/', $source, $path);
            $this->assertDoesNotMatchRegularExpression('/method="get"[^>]*>\s*@csrf/', $source, $path);
        }

        foreach ([self::TRACKING_FORMS[0], self::TRACKING_FORMS[2]] as $path) {
            $source = (string) file_get_contents(base_path($path));

            $this->assertStringContainsString('{{ $typedOrderId ?? \'\' }}', $source, $path);
            $this->assertStringContainsString('{{ $typedPhoneNumber ?? \'\' }}', $source, $path);
        }
    }

    private function bootAsterTheme(): void
    {
        $themePath = base_path('resources/themes/theme_aster');

        config(['app.theme' => 'theme_aster']);

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }
}

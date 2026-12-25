<?php

namespace Tests\Feature\Cart;

use App\Models\User;
use App\Utils\Helpers;
use App\View\Composers\WebConfigComposer;
use Devrabiul\ToastMagic\ToastMagic;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class SignedInEmptyCartPageTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public static function themes(): array
    {
        return [
            'default theme' => ['default'],
            'aster theme' => ['theme_aster'],
        ];
    }

    #[Test]
    #[DataProvider('themes')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function a_signed_in_customer_with_an_empty_cart_sees_the_cart_page_without_a_login_prompt(string $theme): void
    {
        $this->bootTheme(theme: $theme);
        $customer = $this->customerWithEmptyCart();

        $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('shop-cart'))
            ->assertOk();

        $this->assertNotContains(translate('Please login your account'), $this->toastMessages());
    }

    #[Test]
    public function a_signed_in_customer_with_an_empty_cart_is_not_told_to_log_in_at_checkout(): void
    {
        $customer = $this->customerWithEmptyCart();

        $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('checkout-details'))
            ->assertRedirect();

        $this->assertNotContains(translate('Please login your account'), $this->toastMessages());
    }

    private function bootTheme(string $theme): void
    {
        $themePath = base_path('resources/themes/'.$theme);

        config(['app.theme' => $theme]);

        if (! defined('VIEW_FILE_NAMES')) {
            define('VIEW_FILE_NAMES', include $themePath.'/file_names.php');
        }

        $this->app['view']->addLocation($themePath);

        Paginator::useBootstrap();
        Helpers::currency_load();
        View::share('language', getWebConfig(name: 'language') ?? []);
        View::composer('*', WebConfigComposer::class);
    }

    private function toastMessages(): array
    {
        return collect(session(ToastMagic::SESSION_KEY, []))->pluck('message')->all();
    }

    private function customerWithEmptyCart(): User
    {
        $customer = User::query()->create([
            'f_name' => 'Empty',
            'l_name' => 'Cart',
            'phone' => '0180000'.random_int(1000, 9999),
            'email' => 'empty-cart-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
            'is_active' => 1,
        ]);

        DB::table('carts')->where('customer_id', $customer->id)->delete();

        return $customer;
    }
}

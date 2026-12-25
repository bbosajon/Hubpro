<?php

namespace Tests\Feature\Order;

use App\Http\Controllers\Web\v6\CustomerOrderActionController;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CustomerAccountPaymentRouteTest extends TestCase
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

    public function test_the_account_payment_route_is_no_longer_registered(): void
    {
        $this->assertFalse(Route::has('account-payment'));
        $this->assertFalse(method_exists(CustomerOrderActionController::class, 'payment'));
    }

    public function test_a_signed_in_customer_gets_404_on_the_removed_payment_page(): void
    {
        $this->actingAs($this->createCustomer(), 'customer')
            ->get('customer/orders/payment')
            ->assertNotFound();
    }

    public function test_the_legacy_account_payment_url_no_longer_redirects(): void
    {
        $this->actingAs($this->createCustomer(), 'customer')
            ->get('account-payment')
            ->assertNotFound();
    }

    private function createCustomer(): User
    {
        return User::query()->forceCreate([
            'name' => 'Account Payment',
            'f_name' => 'Account',
            'l_name' => 'Payment',
            'email' => Str::random(12).'@example.test',
            'phone' => '+1'.random_int(2000000000, 9999999999),
            'password' => bcrypt(Str::random(16)),
            'is_active' => 1,
        ]);
    }
}

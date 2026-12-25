<?php

namespace Tests\Feature\Console;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Session;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class E2eCustomerSessionTest extends TestCase
{
    use DatabaseTransactions;

    private string $outputPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outputPath = sys_get_temp_dir().'/e2e-customer-session-'.uniqid().'.json';
    }

    protected function tearDown(): void
    {
        File::delete($this->outputPath);

        parent::tearDown();
    }

    #[Test]
    public function it_writes_a_storage_state_holding_the_customers_session(): void
    {
        $customerId = $this->customer(isActive: true);

        $this->artisan('e2e:customer-session', ['--customer' => $customerId, '--output' => $this->outputPath, '--url' => 'https://shop.test'])
            ->assertSuccessful();

        $cookie = json_decode(File::get($this->outputPath), true)['cookies'][0];

        $this->assertSame('shop.test', $cookie['domain']);
        $this->assertSame(0600, fileperms($this->outputPath) & 0777);
        $this->assertSame($customerId, $this->sessionUserId(guard: 'customer', cookieValue: $cookie['value']));
    }

    #[Test]
    public function it_defaults_to_an_active_registered_customer_and_never_the_walking_customer(): void
    {
        $this->customer(isActive: true);

        $this->artisan('e2e:customer-session', ['--output' => $this->outputPath, '--url' => 'https://shop.test'])
            ->assertSuccessful();

        $cookie = json_decode(File::get($this->outputPath), true)['cookies'][0];
        $customer = DB::table('users')->find($this->sessionUserId(guard: 'customer', cookieValue: $cookie['value']));

        $this->assertSame(1, (int) $customer->is_active);
        $this->assertNotSame('walking@customer.com', $customer->email);
    }

    #[Test]
    public function it_refuses_an_inactive_customer(): void
    {
        $this->artisan('e2e:customer-session', ['--customer' => $this->customer(isActive: false), '--output' => $this->outputPath, '--url' => 'https://shop.test'])
            ->expectsOutputToContain('No active customer found')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->outputPath);
    }

    #[Test]
    public function it_refuses_outside_the_local_and_testing_environments(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('e2e:customer-session', ['--output' => $this->outputPath, '--url' => 'https://shop.test'])
            ->expectsOutputToContain('runs only in the local and testing environments')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->outputPath);
    }

    private function sessionUserId(string $guard, string $cookieValue): ?int
    {
        $session = Session::driver();
        $session->setId(CookieValuePrefix::remove(app(Encrypter::class)->decrypt($cookieValue, false)));
        $session->start();

        $userId = $session->get(Auth::guard($guard)->getName());

        return $userId === null ? null : (int) $userId;
    }

    private function customer(bool $isActive): int
    {
        return (int) DB::table('users')->insertGetId([
            'f_name' => 'E2E', 'l_name' => 'Customer', 'phone' => '+8801'.random_int(100000000, 999999999),
            'email' => 'e2e.customer.'.uniqid().'@example.test', 'password' => bcrypt('password'),
            'is_active' => $isActive ? 1 : 0, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}

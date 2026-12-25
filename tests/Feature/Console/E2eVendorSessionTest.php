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

class E2eVendorSessionTest extends TestCase
{
    use DatabaseTransactions;

    private string $outputPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outputPath = sys_get_temp_dir().'/e2e-vendor-session-'.uniqid().'.json';
    }

    protected function tearDown(): void
    {
        File::delete($this->outputPath);

        parent::tearDown();
    }

    #[Test]
    public function it_writes_a_storage_state_holding_the_vendors_session(): void
    {
        $vendorId = $this->vendor(status: 'approved', withShop: true);

        $this->artisan('e2e:vendor-session', ['--vendor' => $vendorId, '--output' => $this->outputPath, '--url' => 'https://shop.test'])
            ->assertSuccessful();

        $cookie = json_decode(File::get($this->outputPath), true)['cookies'][0];

        $this->assertSame('shop.test', $cookie['domain']);
        $this->assertSame(0600, fileperms($this->outputPath) & 0777);
        $this->assertSame($vendorId, $this->sessionUserId(guard: 'seller', cookieValue: $cookie['value']));
    }

    #[Test]
    public function it_refuses_a_vendor_that_is_not_approved_or_has_no_shop(): void
    {
        $pendingVendorId = $this->vendor(status: 'pending', withShop: true);
        $shoplessVendorId = $this->vendor(status: 'approved', withShop: false);

        foreach ([$pendingVendorId, $shoplessVendorId] as $vendorId) {
            $this->artisan('e2e:vendor-session', ['--vendor' => $vendorId, '--output' => $this->outputPath, '--url' => 'https://shop.test'])
                ->expectsOutputToContain('No approved vendor with a shop found')
                ->assertFailed();
        }

        $this->assertFileDoesNotExist($this->outputPath);
    }

    #[Test]
    public function it_refuses_outside_the_local_and_testing_environments(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('e2e:vendor-session', ['--output' => $this->outputPath, '--url' => 'https://shop.test'])
            ->expectsOutputToContain('runs only in the local and testing environments')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->outputPath);
    }

    #[Test]
    public function it_refuses_to_issue_a_session_cookie_for_a_public_host(): void
    {
        $vendorId = $this->vendor(status: 'approved', withShop: true);

        $this->artisan('e2e:vendor-session', ['--vendor' => $vendorId, '--output' => $this->outputPath, '--url' => 'https://shop.example.com'])
            ->expectsOutputToContain('only for localhost, 127.0.0.1 or a .test host')
            ->assertFailed();

        config(['app.url' => 'https://shop.example.com', 'app.playwright_base_url' => null]);

        $this->artisan('e2e:vendor-session', ['--vendor' => $vendorId, '--output' => $this->outputPath])
            ->expectsOutputToContain('runs only when APP_URL is localhost, 127.0.0.1 or a .test host')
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

    private function vendor(string $status, bool $withShop): int
    {
        $vendorId = (int) DB::table('sellers')->insertGetId([
            'f_name' => 'E2E', 'l_name' => 'Vendor', 'phone' => '+8801'.random_int(100000000, 999999999),
            'email' => 'e2e.vendor.'.uniqid().'@example.test', 'password' => bcrypt('password'),
            'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);

        if ($withShop) {
            DB::table('shops')->insert([
                'seller_id' => $vendorId, 'name' => 'E2E Shop', 'slug' => 'e2e-shop-'.$vendorId, 'address' => 'Dhaka',
                'contact' => '0170', 'banner' => 'def.png', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $vendorId;
    }
}

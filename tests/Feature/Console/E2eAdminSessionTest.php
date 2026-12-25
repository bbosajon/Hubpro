<?php

namespace Tests\Feature\Console;

use App\Models\Admin;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Session;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class E2eAdminSessionTest extends TestCase
{
    use DatabaseTransactions;

    private string $outputPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outputPath = storage_path('framework/testing/e2e-admin-session-'.uniqid().'.json');
    }

    protected function tearDown(): void
    {
        File::delete($this->outputPath);

        parent::tearDown();
    }

    #[Test]
    public function it_writes_a_storage_state_holding_the_admins_session(): void
    {
        $admin = $this->superAdmin();

        $this->artisan('e2e:admin-session', ['--admin' => $admin->id, '--output' => $this->outputPath, '--url' => 'https://shop.test'])
            ->assertSuccessful();

        $cookie = json_decode(File::get($this->outputPath), true)['cookies'][0];
        $encrypter = app(Encrypter::class);
        $sessionId = CookieValuePrefix::remove($encrypter->decrypt($cookie['value'], false));

        $this->assertSame(config('session.cookie'), $cookie['name']);
        $this->assertSame('shop.test', $cookie['domain']);
        $this->assertTrue($cookie['httpOnly']);
        $this->assertSame(0600, fileperms($this->outputPath) & 0777);
        $this->assertSame((int) $admin->id, $this->sessionAdminId(sessionId: $sessionId));
    }

    #[Test]
    public function it_refuses_outside_the_local_and_testing_environments(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('e2e:admin-session', ['--output' => $this->outputPath, '--url' => 'https://shop.test'])
            ->expectsOutputToContain('runs only in the local and testing environments')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->outputPath);
    }

    #[Test]
    public function it_refuses_an_inactive_or_unknown_admin(): void
    {
        $this->artisan('e2e:admin-session', ['--admin' => 999999999, '--output' => $this->outputPath, '--url' => 'https://shop.test'])
            ->expectsOutputToContain('No active admin found')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->outputPath);
    }

    private function sessionAdminId(string $sessionId): ?int
    {
        $session = Session::driver();
        $session->setId($sessionId);
        $session->start();

        $adminId = $session->get(Auth::guard('admin')->getName());

        return $adminId === null ? null : (int) $adminId;
    }

    private function superAdmin(): Admin
    {
        return Admin::query()->where('admin_role_id', 1)->where('status', 1)->orderBy('id')->first()
            ?? Admin::query()->findOrFail(DB::table('admins')->insertGetId([
                'name' => 'E2E Session Admin', 'email' => 'e2e.session.admin@example.test', 'password' => bcrypt('password'),
                'admin_role_id' => 1, 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]));
    }
}

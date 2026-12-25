<?php

namespace Tests\Feature\Console;

use App\Console\Commands\E2eQaAccounts;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class E2eQaAccountsTest extends TestCase
{
    use DatabaseTransactions;

    private string $outputPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->outputPath = sys_get_temp_dir().'/e2e-qa-accounts-'.uniqid().'.json';
    }

    protected function tearDown(): void
    {
        File::delete($this->outputPath);

        parent::tearDown();
    }

    #[Test]
    public function it_creates_the_qa_accounts_and_writes_their_credentials_privately(): void
    {
        $accounts = $this->runCommand();

        $customer = DB::table('users')->find($accounts['customer']['id']);
        $vendor = DB::table('sellers')->find($accounts['vendor']['id']);
        $shop = DB::table('shops')->where('seller_id', $vendor->id)->first();
        $deliveryMan = DB::table('delivery_men')->find($accounts['delivery_man']['id']);

        $this->assertSame(0600, fileperms($this->outputPath) & 0777);
        $this->assertSame(E2eQaAccounts::CUSTOMER_EMAIL, $customer->email);
        $this->assertSame(1, (int) $customer->is_active);
        $this->assertSame(1, (int) $customer->is_phone_verified);
        $this->assertTrue(Hash::check($accounts['customer']['password'], $customer->password));
        $this->assertSame('approved', $vendor->status);
        $this->assertTrue(Hash::check($accounts['vendor']['password'], $vendor->password));
        $this->assertNotNull($shop);
        $this->assertSame(0, (int) $shop->temporary_close);
        $this->assertTrue(DB::table('seller_wallets')->where('seller_id', $vendor->id)->exists());
        $this->assertSame(0, (int) $deliveryMan->seller_id);
        $this->assertSame(1, (int) $deliveryMan->is_active);
        $this->assertSame('+880', $deliveryMan->country_code);
        $this->assertSame(E2eQaAccounts::DELIVERY_MAN_PHONE, $deliveryMan->phone);
        $this->assertTrue(Hash::check($accounts['delivery_man']['password'], $deliveryMan->password));
    }

    #[Test]
    public function a_second_run_refreshes_the_same_rows_with_new_passwords(): void
    {
        $first = $this->runCommand();
        DB::table('users')->where('id', $first['customer']['id'])->update(['is_active' => 0, 'is_temp_blocked' => 1]);
        DB::table('sellers')->where('id', $first['vendor']['id'])->update(['status' => 'suspended']);
        DB::table('shops')->where('seller_id', $first['vendor']['id'])->update(['temporary_close' => 1]);

        $second = $this->runCommand();

        foreach (['customer', 'vendor', 'delivery_man'] as $account) {
            $this->assertSame($first[$account]['id'], $second[$account]['id']);
            $this->assertNotSame($first[$account]['password'], $second[$account]['password']);
        }

        $this->assertSame(1, DB::table('users')->where('email', E2eQaAccounts::CUSTOMER_EMAIL)->count());
        $this->assertSame(1, DB::table('sellers')->where('email', E2eQaAccounts::VENDOR_EMAIL)->count());
        $this->assertSame(1, DB::table('shops')->where('seller_id', $second['vendor']['id'])->count());
        $this->assertSame(1, DB::table('delivery_men')->where('email', E2eQaAccounts::DELIVERY_MAN_EMAIL)->count());
        $this->assertSame(1, (int) DB::table('users')->find($second['customer']['id'])->is_active);
        $this->assertSame(0, (int) DB::table('users')->find($second['customer']['id'])->is_temp_blocked);
        $this->assertSame('approved', DB::table('sellers')->find($second['vendor']['id'])->status);
        $this->assertSame(0, (int) DB::table('shops')->where('seller_id', $second['vendor']['id'])->value('temporary_close'));
    }

    #[Test]
    public function it_never_prints_a_password(): void
    {
        Artisan::call('e2e:qa-accounts', ['--output' => $this->outputPath]);
        $output = Artisan::output();
        $accounts = json_decode(File::get($this->outputPath), true);

        $this->assertStringContainsString($this->outputPath, $output);

        foreach (['customer', 'vendor', 'delivery_man'] as $account) {
            $this->assertStringNotContainsString($accounts[$account]['password'], $output);
        }
    }

    #[Test]
    public function it_refuses_when_another_delivery_man_holds_the_qa_phone(): void
    {
        DB::table('delivery_men')->insert([
            'seller_id' => 0, 'f_name' => 'Other', 'country_code' => '+880', 'phone' => E2eQaAccounts::DELIVERY_MAN_PHONE,
            'email' => 'other.deliveryman@example.test', 'password' => bcrypt('password'), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('e2e:qa-accounts', ['--output' => $this->outputPath])
            ->expectsOutputToContain('already uses the QA delivery man phone')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->outputPath);
    }

    #[Test]
    public function it_refuses_outside_the_local_and_testing_environments(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('e2e:qa-accounts', ['--output' => $this->outputPath])
            ->expectsOutputToContain('runs only in the local and testing environments')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->outputPath);
        $this->assertFalse(DB::table('users')->where('email', E2eQaAccounts::CUSTOMER_EMAIL)->exists());
    }

    #[Test]
    public function it_refuses_when_the_app_url_is_not_a_local_development_host(): void
    {
        config(['app.url' => 'https://shop.example.com']);

        $this->artisan('e2e:qa-accounts', ['--output' => $this->outputPath])
            ->expectsOutputToContain('runs only when APP_URL is localhost, 127.0.0.1 or a .test host')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->outputPath);
        $this->assertFalse(DB::table('users')->where('email', E2eQaAccounts::CUSTOMER_EMAIL)->exists());
    }

    private function runCommand(): array
    {
        $this->artisan('e2e:qa-accounts', ['--output' => $this->outputPath])->assertSuccessful();

        return json_decode(File::get($this->outputPath), true);
    }
}

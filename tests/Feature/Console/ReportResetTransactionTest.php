<?php

namespace Tests\Feature\Console;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReportResetTransactionTest extends TestCase
{
    private const SCRATCH_DATABASE = '6valley_reset_transaction_test';

    private string $connectionName;

    private string $originalDatabase;

    private string $storagePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->connectionName = DB::getDefaultConnection();
        $this->originalDatabase = (string) config("database.connections.{$this->connectionName}.database");

        DB::statement('DROP DATABASE IF EXISTS `'.self::SCRATCH_DATABASE.'`');
        DB::statement('CREATE DATABASE `'.self::SCRATCH_DATABASE.'`');
        $this->useDatabase(database: self::SCRATCH_DATABASE);
        $this->createScratchSchema();

        $this->storagePath = sys_get_temp_dir().'/report-reset-test-'.uniqid();
        File::ensureDirectoryExists($this->storagePath.'/app');
        $this->app->useStoragePath($this->storagePath);
    }

    protected function tearDown(): void
    {
        DB::statement('DROP DATABASE IF EXISTS `'.self::SCRATCH_DATABASE.'`');
        $this->useDatabase(database: $this->originalDatabase);
        File::deleteDirectory($this->storagePath);

        parent::tearDown();
    }

    public function test_money_mode_empties_ledgers_and_zeroes_balances_but_keeps_orders(): void
    {
        $this->artisan('report:reset-transaction', ['--money' => true, '--yes' => true, '--no-backup' => true])->assertSuccessful();

        $this->assertSame(0, DB::table('order_transactions')->count());
        $this->assertSame(0, DB::table('ledger_entries')->count());
        $this->assertSame(0, DB::table('wallet_transactions')->count());
        $this->assertSame(1, DB::table('ledger_accounts')->count());
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame(1, DB::table('order_details')->count());
        $this->assertSame(['tax_for_orders'], DB::table('order_taxes')->pluck('tax_for')->all());
        $this->assertSame(1, DB::table('referral_customers')->where('is_used', 1)->count());
        $this->assertEquals(0, DB::table('users')->where('id', 7)->value('wallet_balance'));
        $this->assertEquals(0, DB::table('seller_wallets')->value('total_earning'));
    }

    public function test_all_mode_also_empties_orders_and_resets_referral_usage(): void
    {
        $this->artisan('report:reset-transaction', ['--all' => true, '--yes' => true, '--no-backup' => true])->assertSuccessful();

        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(0, DB::table('order_details')->count());
        $this->assertSame(0, DB::table('order_taxes')->count());
        $this->assertSame(0, DB::table('referral_customers')->where('is_used', 1)->count());
        $this->assertSame(1, DB::table('products')->count());
        $this->assertSame(1, DB::table('users')->count());
    }

    public function test_status_changes_nothing(): void
    {
        $this->artisan('report:reset-transaction', ['--status' => true])->assertSuccessful();

        $this->assertSame(1, DB::table('order_transactions')->count());
        $this->assertEquals(50, DB::table('users')->where('id', 7)->value('wallet_balance'));
    }

    public function test_production_is_refused(): void
    {
        $this->app['env'] = 'production';

        $this->artisan('report:reset-transaction', ['--all' => true, '--yes' => true, '--no-backup' => true])->assertFailed();

        $this->assertSame(1, DB::table('orders')->count());
    }

    public function test_a_server_needs_the_database_name_typed_even_with_yes(): void
    {
        $this->app['env'] = 'live';

        $this->artisan('report:reset-transaction', ['--all' => true, '--yes' => true, '--no-backup' => true])
            ->expectsQuestion('Type '.self::SCRATCH_DATABASE.' to continue', 'yes')
            ->assertFailed();

        $this->assertSame(1, DB::table('orders')->count());

        $this->artisan('report:reset-transaction', ['--all' => true, '--no-backup' => true])
            ->expectsQuestion('Type '.self::SCRATCH_DATABASE.' to continue', self::SCRATCH_DATABASE)
            ->assertSuccessful();

        $this->assertSame(0, DB::table('orders')->count());
    }

    public function test_exactly_one_mode_is_required(): void
    {
        $this->artisan('report:reset-transaction')->assertFailed();
        $this->artisan('report:reset-transaction', ['--money' => true, '--all' => true, '--yes' => true, '--no-backup' => true])->assertFailed();

        $this->assertSame(1, DB::table('order_transactions')->count());
    }

    public function test_a_failed_backup_resets_nothing(): void
    {
        $unusableStoragePath = $this->storagePath.'/a-file-not-a-directory';
        File::put($unusableStoragePath, '');
        $this->app->useStoragePath($unusableStoragePath);

        $this->artisan('report:reset-transaction', ['--all' => true, '--yes' => true])->assertFailed();

        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame(1, DB::table('order_transactions')->count());
    }

    public function test_tables_of_other_databases_on_the_server_are_not_treated_as_present(): void
    {
        $this->assertTrue(Schema::hasTable('orders'));
        $this->assertFalse(Schema::hasTable('withdraw_requests'));

        $this->artisan('report:reset-transaction', ['--status' => true])->assertSuccessful();
        $this->artisan('report:reset-transaction', ['--money' => true, '--yes' => true, '--no-backup' => true])->assertSuccessful();
    }

    public function test_a_backup_taken_before_a_reset_restores_the_data(): void
    {
        if (! is_executable('/Applications/MAMP/Library/bin/mysql57/bin/mysqldump') && trim((string) shell_exec('command -v mysqldump')) === '') {
            $this->markTestSkipped('mysqldump is not installed.');
        }

        $this->artisan('report:reset-transaction', ['--all' => true, '--yes' => true])->assertSuccessful();
        $this->assertSame(0, DB::table('orders')->count());

        $backups = File::glob($this->storagePath.'/app/db-backups/transaction-reset/*.sql.gz');
        $this->assertCount(1, $backups);
        $this->assertFileExists($this->storagePath.'/app/db-backups/transaction-reset/.htaccess');

        $this->artisan('report:reset-transaction', ['--restore' => $backups[0], '--yes' => true])->assertSuccessful();

        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame(1, DB::table('order_transactions')->count());
        $this->assertEquals(50, DB::table('users')->where('id', 7)->value('wallet_balance'));
    }

    private function useDatabase(string $database): void
    {
        DB::purge($this->connectionName);
        config(["database.connections.{$this->connectionName}.database" => $database]);
        DB::reconnect($this->connectionName);
    }

    private function createScratchSchema(): void
    {
        foreach (['order_transactions', 'ledger_entries', 'ledger_accounts', 'orders', 'products'] as $table) {
            Schema::create($table, fn (Blueprint $blueprint) => $blueprint->id());
            DB::table($table)->insert(['id' => 1]);
        }

        Schema::create('order_details', function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->foreignId('order_id')->constrained('orders');
        });
        DB::table('order_details')->insert(['order_id' => 1]);

        Schema::create('order_taxes', function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->string('tax_for');
        });
        DB::table('order_taxes')->insert([['tax_for' => 'tax_for_auctions'], ['tax_for' => 'tax_for_orders']]);

        Schema::create('users', function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->decimal('wallet_balance')->default(0);
        });
        DB::table('users')->insert(['id' => 7, 'wallet_balance' => 50]);

        Schema::create('seller_wallets', function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->decimal('total_earning')->default(0);
        });
        DB::table('seller_wallets')->insert(['total_earning' => 75]);

        Schema::create('referral_customers', function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->boolean('is_used')->default(false);
        });
        DB::table('referral_customers')->insert(['is_used' => true]);

        DB::statement('CREATE VIEW wallet_transactions AS SELECT id FROM ledger_entries');
    }
}

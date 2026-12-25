<?php

namespace Tests\Feature\Security;

use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Modules\Auction\app\Console\Commands\LoadTest as AuctionLoadTest;
use Modules\Auction\app\Utils\LoadTest\ScenarioRunner;
use Modules\Wholesale\app\Console\Commands\LoadTest as WholesaleLoadTest;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class LoadTestGuardTest extends TestCase
{
    public static function loadTestCommands(): array
    {
        return [
            'auction' => [AuctionLoadTest::class],
            'wholesale' => [WholesaleLoadTest::class],
        ];
    }

    private function runCommand(string $commandClass, array $options): array
    {
        $command = $this->app->make($commandClass);
        $command->setLaravel($this->app);
        $output = new BufferedOutput;
        $exitCode = $command->run(new ArrayInput($options), $output);

        return [$exitCode, $output->fetch()];
    }

    private function rowCounts(): array
    {
        return collect(['products', 'users', 'sellers', 'categories', 'brands'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])
            ->all();
    }

    #[DataProvider('loadTestCommands')]
    public function test_command_refuses_in_production_and_writes_no_rows(string $commandClass): void
    {
        $this->app['env'] = 'production';
        $before = $this->rowCounts();

        [$exitCode, $output] = $this->runCommand($commandClass, ['--products' => 5]);
        [$purgeExitCode] = $this->runCommand($commandClass, ['--purge' => true]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertSame(Command::FAILURE, $purgeExitCode);
        $this->assertStringContainsString('Refusing to run', $output);
        $this->assertSame($before, $this->rowCounts());
    }

    #[DataProvider('loadTestCommands')]
    public function test_command_refuses_in_staging_without_force(string $commandClass): void
    {
        $this->app['env'] = 'staging';

        [$exitCode, $output] = $this->runCommand($commandClass, ['--products' => 5, '--dry-run' => true]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('--force', $output);
    }

    #[DataProvider('loadTestCommands')]
    public function test_command_runs_in_staging_with_force_and_in_testing(string $commandClass): void
    {
        $this->app['env'] = 'staging';
        [$forcedExitCode, $forcedOutput] = $this->runCommand($commandClass, ['--products' => 5, '--dry-run' => true, '--force' => true]);

        $this->app['env'] = 'testing';
        [$testingExitCode, $testingOutput] = $this->runCommand($commandClass, ['--products' => 5, '--dry-run' => true]);

        $this->assertStringNotContainsString('Refusing to run', $forcedOutput);
        $this->assertStringNotContainsString('Refusing to run', $testingOutput);
        $this->assertSame(Command::SUCCESS, $forcedExitCode);
        $this->assertSame(Command::SUCCESS, $testingExitCode);
    }

    public function test_command_is_registered_in_testing(): void
    {
        $registered = array_keys($this->app[Kernel::class]->all());

        $this->assertContains('auction:load-test', $registered);
        $this->assertContains('wholesale:load-test', $registered);
    }

    public function test_marketplace_scenario_refuses_in_production_and_writes_no_rows(): void
    {
        $this->app['env'] = 'production';
        $before = $this->rowCounts();

        $this->artisan('loadtest:scenario', ['--scale' => 0.001, '--force' => true])
            ->expectsOutputToContain('never generated on production')
            ->assertExitCode(Command::FAILURE);

        $this->assertSame($before, $this->rowCounts());
    }

    public function test_marketplace_scenario_plans_on_any_non_production_database_without_writing(): void
    {
        $before = $this->rowCounts();

        $this->artisan('loadtest:scenario', ['--scale' => 0.001, '--dry-run' => true])
            ->doesntExpectOutputToContain('is not a load-test copy')
            ->expectsOutputToContain('Estimated rows to write')
            ->assertExitCode(Command::SUCCESS);

        $this->assertSame($before, $this->rowCounts());
    }

    public function test_marketplace_scenario_purge_refuses_in_production(): void
    {
        $this->app['env'] = 'production';
        $before = $this->rowCounts();

        $this->artisan('loadtest:scenario', ['--purge' => true, '--force' => true])
            ->expectsOutputToContain('never generated on production')
            ->assertExitCode(Command::FAILURE);

        $this->assertSame($before, $this->rowCounts());
    }

    public function test_scenario_runner_refuses_in_production_before_touching_sellers(): void
    {
        $this->app['env'] = 'production';
        $sellerTokens = DB::table('sellers')->pluck('auth_token', 'id')->all();

        try {
            $this->app->make(ScenarioRunner::class)->resolveIdentities(['customers' => [], 'sellers' => [1]]);
            $this->fail('The scenario runner ran in production.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('disabled', $exception->getMessage());
        }

        $this->assertSame($sellerTokens, DB::table('sellers')->pluck('auth_token', 'id')->all());
    }
}

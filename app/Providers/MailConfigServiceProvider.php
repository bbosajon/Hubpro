<?php

namespace App\Providers;

use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Throwable;

class MailConfigServiceProvider extends ServiceProvider
{
    public const STORED_MAIL_CONFIG_NAMES = ['mail_config', 'mail_config_sendgrid'];

    private const COMMANDS_REPORTING_EFFECTIVE_MAILER = ['about'];

    private const SMTP_TIMEOUT_SECONDS = 10;

    private const REQUIRED_CONFIG_KEYS = ['host', 'port', 'username', 'password', 'encryption', 'driver', 'email_id', 'name'];

    private bool $failureLogged = false;

    public function register(): void
    {
        $this->app->afterResolving('mail.manager', function (): void {
            $this->applyStoredMailConfig();
        });
    }

    public function boot(): void
    {
        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->app['events']->listen(CommandStarting::class, function (CommandStarting $event): void {
            if (in_array($event->command, self::COMMANDS_REPORTING_EFFECTIVE_MAILER, true)) {
                $this->app->make('mail.manager');
            }
        });
    }

    private function applyStoredMailConfig(): void
    {
        if (! isApplicationInstalled()) {
            return;
        }

        try {
            $activeConfig = $this->findActiveStoredConfig();
        } catch (Throwable $exception) {
            $this->logFailureOnce($exception);

            return;
        }

        if ($activeConfig === null || array_diff(self::REQUIRED_CONFIG_KEYS, array_keys($activeConfig)) !== []) {
            return;
        }

        $smtpSettings = [
            'host' => $activeConfig['host'],
            'port' => $activeConfig['port'],
            'username' => $activeConfig['username'],
            'password' => $activeConfig['password'],
            'encryption' => $activeConfig['encryption'],
        ];

        Config::set([
            'mail.driver' => $activeConfig['driver'],
            'mail.default' => $activeConfig['driver'],
            'mail.host' => $smtpSettings['host'],
            'mail.port' => $smtpSettings['port'],
            'mail.username' => $smtpSettings['username'],
            'mail.password' => $smtpSettings['password'],
            'mail.encryption' => $smtpSettings['encryption'],
            'mail.from' => ['address' => $activeConfig['email_id'], 'name' => $activeConfig['name']],
            'mail.sendmail' => '/usr/sbin/sendmail -bs',
            'mail.pretend' => false,
            'mail.mailers.smtp' => ['transport' => 'smtp', 'timeout' => self::SMTP_TIMEOUT_SECONDS] + $smtpSettings,
        ]);
    }

    protected function findActiveStoredConfig(): ?array
    {
        foreach (self::STORED_MAIL_CONFIG_NAMES as $name) {
            $storedConfig = getWebConfig(name: $name);

            if (is_array($storedConfig) && ($storedConfig['status'] ?? 0) == 1) {
                return $storedConfig;
            }
        }

        return null;
    }

    private function logFailureOnce(Throwable $exception): void
    {
        if ($this->failureLogged) {
            return;
        }

        $this->failureLogged = true;

        Log::warning('Stored mail settings could not be loaded; mail keeps its file configuration.', [
            'exception' => $exception::class,
        ]);
    }
}

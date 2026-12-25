<?php

namespace Tests\Feature\Boot;

use App\Providers\MailConfigServiceProvider;
use App\Utils\RequestMemo;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class MailConfigTest extends TestCase
{
    private const STORED_SMTP = [
        'status' => 1,
        'name' => 'Shop Mailer',
        'host' => 'smtp.example.test',
        'driver' => 'smtp',
        'port' => '2525',
        'username' => 'mail-user',
        'email_id' => 'shop@example.test',
        'encryption' => 'tls',
        'password' => 'mail-secret',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (MailConfigServiceProvider::STORED_MAIL_CONFIG_NAMES as $name) {
            RequestMemo::forget(key: 'web-config:value:'.$name);
            RequestMemo::remember(key: 'web-config:value:'.$name, resolver: fn () => null);
        }
    }

    private function registerProvider(?array $stored, ?RuntimeException $failure = null): void
    {
        $provider = new class($this->app, $stored, $failure) extends MailConfigServiceProvider
        {
            public function __construct($app, private ?array $stored, private ?RuntimeException $failure)
            {
                parent::__construct($app);
            }

            protected function findActiveStoredConfig(): ?array
            {
                if ($this->failure !== null) {
                    throw $this->failure;
                }

                return $this->stored;
            }
        };

        $provider->register();
        $provider->boot();
        $this->app->forgetInstance('mail.manager');
    }

    public function test_stored_smtp_values_are_applied_when_mail_manager_resolves(): void
    {
        $this->registerProvider(self::STORED_SMTP);

        $this->assertNotSame('mail-secret', config('mail.password'));

        $this->app->make('mail.manager');

        $this->assertSame('smtp', config('mail.default'));
        $this->assertSame('smtp', config('mail.driver'));
        $this->assertSame('smtp.example.test', config('mail.host'));
        $this->assertSame('2525', config('mail.port'));
        $this->assertSame('mail-user', config('mail.username'));
        $this->assertSame('mail-secret', config('mail.password'));
        $this->assertSame('tls', config('mail.encryption'));
        $this->assertSame(['address' => 'shop@example.test', 'name' => 'Shop Mailer'], config('mail.from'));
        $this->assertSame('smtp.example.test', config('mail.mailers.smtp.host'));
        $this->assertSame('mail-secret', config('mail.mailers.smtp.password'));
    }

    public function test_sendgrid_host_is_applied_as_stored(): void
    {
        $this->registerProvider(['host' => 'smtp.sendgrid.net', 'username' => 'apikey'] + self::STORED_SMTP);

        $this->app->make('mail.manager');

        $this->assertSame('smtp.sendgrid.net', config('mail.host'));
        $this->assertSame('apikey', config('mail.mailers.smtp.username'));
    }

    public function test_untouched_keys_of_the_mail_file_survive(): void
    {
        $markdown = config('mail.markdown');

        $this->registerProvider(self::STORED_SMTP);
        $this->app->make('mail.manager');

        $this->assertSame($markdown, config('mail.markdown'));
        $this->assertArrayHasKey('markdown', config('mail'));
    }

    public function test_nothing_changes_when_no_stored_mail_setting_is_active(): void
    {
        $before = config('mail');

        $this->registerProvider(null);
        $this->app->make('mail.manager');

        $this->assertSame($before, config('mail'));
    }

    public function test_a_stored_row_missing_a_key_leaves_mail_on_its_file_values(): void
    {
        $before = config('mail');
        $incomplete = self::STORED_SMTP;
        unset($incomplete['encryption']);

        $this->registerProvider($incomplete);
        $this->app->make('mail.manager');

        $this->assertSame($before, config('mail'));
    }

    public function test_nothing_is_applied_before_the_mail_manager_resolves(): void
    {
        $before = config('mail');

        $this->registerProvider(self::STORED_SMTP);

        $this->assertSame($before, config('mail'));
    }

    public function test_a_failing_lookup_is_logged_once_and_mail_keeps_its_file_values(): void
    {
        $before = config('mail');
        Log::shouldReceive('warning')->once();

        $this->registerProvider(null, new RuntimeException('database unreachable'));
        $this->app->make('mail.manager');
        $this->app->forgetInstance('mail.manager');
        $this->app->make('mail.manager');

        $this->assertSame($before, config('mail'));
    }

    public function test_about_reports_the_stored_mail_driver(): void
    {
        $this->registerProvider(['driver' => 'smtp'] + self::STORED_SMTP);
        config(['mail.default' => 'array']);
        $this->dispatchCommandEventsAsOutsideTests();

        Artisan::call('about', ['--only' => 'drivers', '--json' => true]);

        $drivers = json_decode(Artisan::output(), true)['drivers'];

        $this->assertSame('smtp', $drivers['mail']);
        $this->assertStringNotContainsString('mail-secret', Artisan::output());
    }

    public function test_cached_config_holds_no_stored_mail_secret(): void
    {
        $cachePath = sys_get_temp_dir().'/mail-config-test-'.uniqid().'.php';
        $originalRow = DB::table('business_settings')->where('type', 'mail_config')->first();
        $storedSecret = 'cache-probe-secret-'.uniqid();

        DB::table('business_settings')->updateOrInsert(
            ['type' => 'mail_config'],
            ['value' => json_encode(['password' => $storedSecret, 'username' => 'cache-probe-user'] + self::STORED_SMTP)],
        );
        $this->setConfigCachePath($cachePath);

        try {
            $this->assertSame($cachePath, $this->app->getCachedConfigPath());

            Artisan::call('config:cache');

            $this->assertFileExists($cachePath);
            $cachedConfig = file_get_contents($cachePath);
            $this->assertStringNotContainsString($storedSecret, $cachedConfig);
            $this->assertStringNotContainsString('cache-probe-user', $cachedConfig);
        } finally {
            $this->setConfigCachePath(null);
            @unlink($cachePath);

            if ($originalRow === null) {
                DB::table('business_settings')->where('type', 'mail_config')->delete();
            } else {
                DB::table('business_settings')->where('type', 'mail_config')->update(['value' => $originalRow->value]);
            }
        }
    }

    private function dispatchCommandEventsAsOutsideTests(): void
    {
        $kernel = $this->app->make(ConsoleKernel::class);
        $kernel->rerouteSymfonyCommandEvents();
        $kernel->setArtisan(null);
    }

    private function setConfigCachePath(?string $path): void
    {
        if ($path === null) {
            putenv('APP_CONFIG_CACHE');
            unset($_ENV['APP_CONFIG_CACHE'], $_SERVER['APP_CONFIG_CACHE']);

            return;
        }

        putenv('APP_CONFIG_CACHE='.$path);
        $_ENV['APP_CONFIG_CACHE'] = $path;
        $_SERVER['APP_CONFIG_CACHE'] = $path;
    }
}

<?php

namespace Tests\Feature\Providers;

use App\Providers\AppServiceProvider;
use Illuminate\Contracts\Console\Kernel;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

class RuntimeTimezoneTest extends TestCase
{
    private string $originalPhpTimezone;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalPhpTimezone = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->originalPhpTimezone);

        parent::tearDown();
    }

    private function applyTimezone(mixed $timezone): void
    {
        $provider = new class($this->app) extends AppServiceProvider
        {
            public function apply(mixed $timezone): void
            {
                $this->applyTimezone(timezone: $timezone);
            }
        };

        $provider->apply($timezone);
    }

    public static function adminDropdownAliasZones(): array
    {
        return [
            'India' => ['Asia/Calcutta'],
            'US Eastern' => ['US/Eastern'],
            'Nepal' => ['Asia/Katmandu'],
            'Canada Newfoundland' => ['Canada/Newfoundland'],
            'Etc GMT' => ['Etc/GMT+12'],
        ];
    }

    public function test_a_canonical_zone_is_applied(): void
    {
        $this->applyTimezone('Europe/Paris');

        $this->assertSame('Europe/Paris', config('app.timezone'));
        $this->assertSame('Europe/Paris', date_default_timezone_get());
    }

    #[DataProvider('adminDropdownAliasZones')]
    public function test_a_backward_compatible_alias_zone_is_applied(string $timezone): void
    {
        $this->applyTimezone($timezone);

        $this->assertSame($timezone, config('app.timezone'));
        $this->assertSame($timezone, date_default_timezone_get());
    }

    public function test_an_unknown_zone_is_ignored(): void
    {
        $this->applyTimezone('Mars/Olympus');

        $this->assertSame('Asia/Dhaka', config('app.timezone'));
        $this->assertSame($this->originalPhpTimezone, date_default_timezone_get());
    }

    public function test_the_schedule_timezone_stays_pinned_while_the_app_timezone_follows_the_setting(): void
    {
        $this->applyTimezone('US/Eastern');

        $this->assertSame('US/Eastern', config('app.timezone'));
        $this->assertSame('Asia/Dhaka', $this->scheduleTimezone());
    }

    private function scheduleTimezone(): string
    {
        $kernel = $this->app->make(Kernel::class);
        $method = new ReflectionMethod($kernel, 'scheduleTimezone');

        return (string) $method->invoke($kernel);
    }
}

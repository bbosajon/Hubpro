<?php

namespace Tests\Feature\Builder;

use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Modules\Builder\app\Http\Middleware\SuppressStorefrontMail;
use Modules\Builder\app\Utils\StorefrontMailSwitch;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class StorefrontMailSuppressionTest extends TestCase
{
    private const MARKER = 'builder-mail-suppression-test.marker';

    protected function setUp(): void
    {
        parent::setUp();

        config(['queue.default' => 'database']);
        File::delete($this->markerPath());
        DB::table('jobs')->delete();
    }

    protected function tearDown(): void
    {
        DB::table('jobs')->delete();
        File::delete($this->markerPath());
        $this->app->make(StorefrontMailSwitch::class)->reset();

        parent::tearDown();
    }

    public function test_job_created_in_suppressed_storefront_request_sends_no_mail(): void
    {
        config(['builder.storefront_mail_enabled' => false]);

        $this->enterStorefrontRequest();
        $this->dispatchMailJob();
        $this->app->make(StorefrontMailSwitch::class)->reset();

        $this->runQueuedJob();

        $this->assertSame(0, $this->sentCount());
        $this->assertFalse($this->app->make(StorefrontMailSwitch::class)->isSuppressed());
    }

    public function test_job_created_in_storefront_request_sends_mail_when_flag_is_on(): void
    {
        config(['builder.storefront_mail_enabled' => true]);

        $this->enterStorefrontRequest();
        $this->dispatchMailJob();

        $this->runQueuedJob();

        $this->assertSame(1, $this->sentCount());
    }

    public function test_job_created_outside_a_storefront_request_is_unaffected(): void
    {
        config(['builder.storefront_mail_enabled' => false]);

        $this->dispatchMailJob();

        $this->runQueuedJob();

        $this->assertSame(1, $this->sentCount());
    }

    private function enterStorefrontRequest(): void
    {
        $this->app->make(SuppressStorefrontMail::class)->handle(request(), fn () => response('ok'));
    }

    private function dispatchMailJob(): void
    {
        $markerPath = $this->markerPath();

        Queue::connection('database')->push(function () use ($markerPath): void {
            $outcome = Event::until(new MessageSending(new Email, []));

            if ($outcome !== false) {
                file_put_contents($markerPath, '1', FILE_APPEND);
            }
        });
    }

    private function runQueuedJob(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'default']);
    }

    private function markerPath(): string
    {
        return sys_get_temp_dir().'/'.self::MARKER;
    }

    private function sentCount(): int
    {
        return is_file($this->markerPath()) ? strlen(file_get_contents($this->markerPath())) : 0;
    }
}

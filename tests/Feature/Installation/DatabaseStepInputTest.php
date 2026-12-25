<?php

namespace Tests\Feature\Installation;

use App\Http\Controllers\InstallController;
use Illuminate\Http\Request;
use Tests\TestCase;

class DatabaseStepInputTest extends TestCase
{
    public function test_a_failed_database_check_keeps_every_typed_field(): void
    {
        $request = Request::create('/database_installation', 'POST', [
            'DB_HOST' => '127.0.0.1',
            'DB_DATABASE' => 'missing_database_'.bin2hex(random_bytes(4)),
            'DB_USERNAME' => 'missing_user_'.bin2hex(random_bytes(4)),
            'DB_PASSWORD' => 'wrong-password',
        ]);
        $request->setLaravelSession($this->app['session.store']);
        $this->app->instance('request', $request);

        $response = $this->app->make(InstallController::class)->databaseInstallation($request);

        $this->assertStringEndsWith('/step3', $response->getTargetUrl());
        $this->assertSame('Database error!', session('error'));
        $this->assertSame([
            'DB_HOST' => '127.0.0.1',
            'DB_DATABASE' => $request['DB_DATABASE'],
            'DB_USERNAME' => $request['DB_USERNAME'],
            'DB_PASSWORD' => 'wrong-password',
        ], session('_old_input'));
    }
}

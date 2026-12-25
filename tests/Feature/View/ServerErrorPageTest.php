<?php

namespace Tests\Feature\View;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ServerErrorPageTest extends TestCase
{
    private const EXCEPTION_MESSAGE = 'Internal detail that must stay private';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        Route::match(['GET', 'POST'], '/server-error-page-probe', fn () => abort(500, self::EXCEPTION_MESSAGE));
    }

    public function test_a_failed_page_shows_the_message_and_a_reload_link(): void
    {
        $response = $this->get('/server-error-page-probe?page=2');

        $response->assertStatus(500);
        $response->assertSee('Something went wrong');
        $response->assertSee('Reload now');
        $response->assertSee('Home');
    }

    public function test_a_failed_form_submission_offers_no_reload(): void
    {
        $response = $this->post('/server-error-page-probe');

        $response->assertStatus(500);
        $response->assertSee('Home');
        $response->assertDontSee('Reload now');
    }

    public function test_the_exception_message_never_reaches_the_customer(): void
    {
        $response = $this->get('/server-error-page-probe');

        $response->assertStatus(500);
        $response->assertDontSee(self::EXCEPTION_MESSAGE);
    }

    public function test_the_page_reads_nothing_from_settings_or_translations(): void
    {
        $this->app['view']->addNamespace('errors', resource_path('views/errors'));

        foreach (['errors.500', 'errors::500'] as $viewName) {
            $view = view($viewName);
            $view->render();

            $this->assertArrayNotHasKey('web_config', $view->getData());
        }

        $this->assertStringNotContainsString('translate(', file_get_contents(resource_path('views/errors/500.blade.php')));
    }
}

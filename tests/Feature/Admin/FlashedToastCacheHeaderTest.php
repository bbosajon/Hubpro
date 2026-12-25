<?php

namespace Tests\Feature\Admin;

use Devrabiul\ToastMagic\Facades\ToastMagic;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class FlashedToastCacheHeaderTest extends TestCase
{
    private const PAGE_URI = '/testing/flashed-toast/page';

    private const TOAST_PAGE_URI = '/testing/flashed-toast/toast-page';

    private const TOAST_REDIRECT_URI = '/testing/flashed-toast/toast-redirect';

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->group(function (): void {
            Route::get(self::PAGE_URI, fn (): string => '<html><body>page</body></html>');
            Route::get(self::TOAST_PAGE_URI, function (): string {
                ToastMagic::success('Saved');

                return '<html><body>toast page</body></html>';
            });
            Route::get(self::TOAST_REDIRECT_URI, function () {
                ToastMagic::success('Saved');

                return redirect(self::PAGE_URI);
            });
        });
    }

    public function test_page_without_flashed_messages_keeps_default_caching(): void
    {
        $this->assertNoStoreHeader($this->get(self::PAGE_URI), expected: false);
    }

    public function test_page_rendering_a_flashed_toast_is_not_stored(): void
    {
        $this->assertNoStoreHeader($this->get(self::TOAST_PAGE_URI), expected: true);
    }

    public function test_redirect_carrying_a_toast_is_left_alone_and_its_landing_page_is_not_stored(): void
    {
        $redirect = $this->get(self::TOAST_REDIRECT_URI);

        $redirect->assertRedirect(self::PAGE_URI);
        $this->assertNoStoreHeader($redirect, expected: false);

        $this->assertNoStoreHeader($this->get(self::PAGE_URI), expected: true);
        $this->assertNoStoreHeader($this->get(self::PAGE_URI), expected: false);
    }

    public function test_page_rendering_flashed_validation_errors_is_not_stored(): void
    {
        $response = $this->withSession(['errors' => (new ViewErrorBag)->put('default', new MessageBag(['name' => 'Required']))])
            ->get(self::PAGE_URI);

        $this->assertNoStoreHeader($response, expected: true);
    }

    private function assertNoStoreHeader(TestResponse $response, bool $expected): void
    {
        $this->assertSame($expected, str_contains((string) $response->headers->get('Cache-Control'), 'no-store'));
    }
}

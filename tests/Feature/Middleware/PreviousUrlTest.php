<?php

namespace Tests\Feature\Middleware;

use App\Services\New\RecaptchaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class PreviousUrlTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const CAPTCHA_URI = '/g-recaptcha-session-store';

    private const LIGHT_PAGE_URI = '/system/language-state';

    private const MISSING_SLUG = 'previous-url-test-missing-product-slug';

    private const MISSING_FLASH_DEAL_ID = '999999999';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();
    }

    public function test_the_captcha_image_never_becomes_the_previous_url(): void
    {
        $pageUrl = url('/products');

        $this->withSession(['_previous' => ['url' => $pageUrl]])
            ->get(self::CAPTCHA_URI.'?sessionKey='.RecaptchaService::CAPTCHA_SESSION_KEYS[0])
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');

        $this->assertSame($pageUrl, session('_previous.url'));
    }

    public function test_a_subresource_fetch_never_becomes_the_previous_url(): void
    {
        $pageUrl = url('/products');

        $this->withSession(['_previous' => ['url' => $pageUrl]])
            ->withHeader('Sec-Fetch-Dest', 'image')
            ->get(self::LIGHT_PAGE_URI);

        $this->assertSame($pageUrl, session('_previous.url'));
    }

    public function test_a_page_navigation_still_becomes_the_previous_url(): void
    {
        $this->withSession(['_previous' => ['url' => url('/products')]])
            ->withHeader('Sec-Fetch-Dest', 'document')
            ->get(self::LIGHT_PAGE_URI);

        $this->assertSame(url(self::LIGHT_PAGE_URI), session('_previous.url'));
    }

    public function test_a_missing_product_sends_the_customer_home_not_back_to_the_captcha(): void
    {
        $this->withSession(['_previous' => ['url' => url(self::CAPTCHA_URI.'?sessionKey=x')]])
            ->get(route('product', ['slug' => self::MISSING_SLUG]))
            ->assertRedirect(route('home'));
    }

    public function test_a_missing_flash_deal_sends_the_customer_home_not_back_to_the_captcha(): void
    {
        $this->withSession(['_previous' => ['url' => url(self::CAPTCHA_URI.'?sessionKey=x')]])
            ->get(route('flash-deals', ['id' => self::MISSING_FLASH_DEAL_ID]))
            ->assertRedirect(route('home'));
    }

    #[RunInSeparateProcess]
    public function test_the_categories_page_sends_aster_customers_home_not_back_to_the_captcha(): void
    {
        config(['app.theme' => 'theme_aster']);

        $this->withSession(['_previous' => ['url' => url(self::CAPTCHA_URI.'?sessionKey=x')]])
            ->get(route('categories'))
            ->assertRedirect(route('home'));
    }
}

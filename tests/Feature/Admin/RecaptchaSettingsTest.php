<?php

namespace Tests\Feature\Admin;

use App\Services\New\BusinessSettingService;
use App\Services\New\RecaptchaService;
use App\Utils\RequestMemo;
use Devrabiul\ToastMagic\ToastMagic;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Admin\Concerns\InteractsWithConnectionTests;
use Tests\TestCase;

class RecaptchaSettingsTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithConnectionTests;

    private const SITE_KEY = 'settings-test-site-key';

    private const SECRET_KEY = 'settings-test-secret-key';

    private const GOOGLE_URL = 'www.google.com/recaptcha/*';

    private const TEST_ROUTE = 'admin.settings.third-party.recaptcha.connection-test';

    private const REJECTED_WARNING = 'Saved, but Google rejected these keys. Visitors see the default captcha until the keys are fixed.';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['app.mode' => 'live']);
        app(RecaptchaService::class)->clearCredentialsRejection();
        RequestMemo::flush();
    }

    #[Test]
    public function saving_keys_whose_site_key_the_browser_could_not_load_marks_them_rejected(): void
    {
        Http::fake([self::GOOGLE_URL => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);

        $this->saveSettings(input: ['browser_probe_status' => 'failed', 'browser_probe_token' => ''])
            ->assertRedirect()
            ->assertSessionHas(ToastMagic::SESSION_KEY, fn (mixed $toasts): bool => $this->hasToast(toasts: $toasts, message: self::REJECTED_WARNING));

        $this->assertKeysRejected();
        RequestMemo::flush();
        $this->assertSame(0, getWebConfig(name: 'recaptcha')['status']);
    }

    #[Test]
    public function saving_keys_with_a_secret_google_rejects_marks_them_rejected(): void
    {
        Http::fake([self::GOOGLE_URL => Http::response(['success' => false, 'error-codes' => ['invalid-input-secret']])]);

        $this->saveSettings(input: ['browser_probe_status' => 'passed', 'browser_probe_token' => 'browser-token'])->assertRedirect();

        $this->assertKeysRejected();
    }

    #[Test]
    public function saving_keys_that_work_together_clears_an_earlier_rejection(): void
    {
        app(RecaptchaService::class)->markCredentialsRejected(siteKey: self::SITE_KEY, secretKey: self::SECRET_KEY);
        Http::fake([self::GOOGLE_URL => Http::response(['success' => true, 'score' => 0.9, 'hostname' => parse_url(route(self::TEST_ROUTE), PHP_URL_HOST)])]);

        $this->saveSettings(input: ['browser_probe_status' => 'passed', 'browser_probe_token' => 'browser-token'])
            ->assertSessionHas(ToastMagic::SESSION_KEY, fn (mixed $toasts): bool => $this->hasToast(toasts: $toasts, message: 'Updated successfully'));

        $this->assertFalse(app(RecaptchaService::class)->isCredentialsRejected(siteKey: self::SITE_KEY, secretKey: self::SECRET_KEY));
        RequestMemo::flush();
        $this->assertSame(1, (int) getWebConfig(name: 'recaptcha')['status']);
    }

    #[Test]
    public function a_google_outage_while_saving_leaves_the_keys_usable(): void
    {
        Http::fake([self::GOOGLE_URL => Http::failedConnection('cURL error 28: Operation timed out')]);

        $this->saveSettings(input: ['browser_probe_status' => 'passed', 'browser_probe_token' => 'browser-token'])->assertRedirect();

        $this->assertFalse(app(RecaptchaService::class)->isCredentialsRejected(siteKey: self::SITE_KEY, secretKey: self::SECRET_KEY));
    }

    #[Test]
    public function a_browser_error_from_google_while_saving_never_marks_the_keys_rejected(): void
    {
        Http::fake([self::GOOGLE_URL => Http::sequence()
            ->push(['success' => false, 'error-codes' => ['browser-error']])
            ->push(['success' => false, 'error-codes' => ['timeout-or-duplicate']])]);

        foreach (['browser-error', 'timeout-or-duplicate'] as $errorCode) {
            $this->saveSettings(input: ['browser_probe_status' => 'passed', 'browser_probe_token' => 'browser-token'])->assertRedirect();

            $this->assertFalse(app(RecaptchaService::class)->isCredentialsRejected(siteKey: self::SITE_KEY, secretKey: self::SECRET_KEY), $errorCode);
        }
    }

    #[Test]
    public function saving_without_a_browser_check_never_clears_a_site_key_rejection(): void
    {
        app(RecaptchaService::class)->markCredentialsRejected(siteKey: self::SITE_KEY, secretKey: self::SECRET_KEY);
        Http::fake([self::GOOGLE_URL => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);

        $this->saveSettings(input: [])->assertRedirect();

        $this->assertKeysRejected();
    }

    #[Test]
    public function testing_the_saved_keys_records_the_result(): void
    {
        $this->saveKeysWithoutCheck();
        Http::fake([self::GOOGLE_URL => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);

        $this->postTest(self::TEST_ROUTE, ['site_key' => self::SITE_KEY, 'secret_key' => self::SECRET_KEY, 'browser_probe_status' => 'failed', 'browser_probe_token' => ''])
            ->assertOk();

        $this->assertKeysRejected();
    }

    #[Test]
    public function testing_keys_that_are_not_saved_leaves_the_saved_keys_alone(): void
    {
        $this->saveKeysWithoutCheck();
        Http::fake([self::GOOGLE_URL => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);

        $this->postTest(self::TEST_ROUTE, ['site_key' => 'typed-but-unsaved', 'secret_key' => self::SECRET_KEY, 'browser_probe_status' => 'failed', 'browser_probe_token' => ''])
            ->assertOk();

        $this->assertFalse(app(RecaptchaService::class)->isCredentialsRejected(siteKey: 'typed-but-unsaved', secretKey: self::SECRET_KEY));
        $this->assertFalse(app(RecaptchaService::class)->isCredentialsRejected(siteKey: self::SITE_KEY, secretKey: self::SECRET_KEY));
    }

    #[Test]
    public function the_settings_page_warns_while_the_saved_keys_are_rejected(): void
    {
        $this->stubAdminLayout();
        $this->saveKeysWithoutCheck();
        app(RecaptchaService::class)->markCredentialsRejected(siteKey: self::SITE_KEY, secretKey: self::SECRET_KEY);

        $this->actingAs($this->masterAdmin(), 'admin')->withSession(['local' => 'en'])
            ->get(route('admin.settings.third-party.captcha'))
            ->assertOk()
            ->assertSee(translate('Google rejected these reCAPTCHA keys'))
            ->assertSee('js/third-party/recaptcha-settings.js', false);
    }

    private function saveSettings(array $input): TestResponse
    {
        return $this->actingAs($this->masterAdmin(), 'admin')
            ->withSession(['local' => 'en'])
            ->post(route('admin.settings.third-party.captcha'), [
                'status' => 1,
                'site_key' => self::SITE_KEY,
                'secret_key' => self::SECRET_KEY,
                ...$input,
            ]);
    }

    private function saveKeysWithoutCheck(): void
    {
        app(BusinessSettingService::class)->updateOrInsert(
            params: ['type' => 'recaptcha'],
            data: ['value' => json_encode(['status' => 1, 'site_key' => self::SITE_KEY, 'secret_key' => self::SECRET_KEY])],
        );
        RequestMemo::flush();
    }

    private function assertKeysRejected(): void
    {
        $this->assertTrue(app(RecaptchaService::class)->isCredentialsRejected(siteKey: self::SITE_KEY, secretKey: self::SECRET_KEY));
    }

    private function hasToast(mixed $toasts, string $message): bool
    {
        return str_contains((string) json_encode($toasts), translate($message));
    }
}

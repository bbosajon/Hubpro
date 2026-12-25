<?php

namespace Tests\Feature\Vendor;

use App\Enums\SessionKey;
use App\Events\VendorRegistrationEvent;
use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Services\New\BusinessSettingService;
use App\Utils\RequestMemo;
use Devrabiul\ToastMagic\ToastMagic;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorRegistrationCaptchaTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const EXPECTED_CAPTCHA = 'AB12C';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Event::fake([VendorRegistrationEvent::class]);
        Storage::fake('public');
        config(['filesystems.storage_default' => 'public']);
        $this->rememberLanguageFiles();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);

        app(BusinessSettingService::class)->updateOrInsert(
            params: ['type' => 'recaptcha'],
            data: ['value' => json_encode(['status' => 0, 'site_key' => '', 'secret_key' => ''])],
        );
        $this->app['cache']->flush();
        RequestMemo::flush();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_wrong_captcha_on_a_plain_form_post_goes_back_with_an_error_toast_and_registers_nothing(): void
    {
        $registrationUrl = route('vendor.auth.registration.index');
        $payload = $this->payload(captcha: 'WRONG');

        $response = $this->withSession(['local' => 'en', SessionKey::VENDOR_RECAPTCHA_KEY => self::EXPECTED_CAPTCHA])
            ->from($registrationUrl)
            ->post(route('vendor.auth.registration.add'), $payload);

        $response->assertRedirect($registrationUrl);
        $this->assertStringNotContainsString('"error"', (string) $response->getContent());
        $this->assertContains('error', $this->toastTypes());
        $this->assertSame('Store', old('shop_name'));
        $this->assertNull(old('password'));
        $this->assertDatabaseMissing('sellers', ['email' => $payload['email']]);
        Event::assertNotDispatched(VendorRegistrationEvent::class);
    }

    public function test_a_wrong_captcha_over_ajax_answers_json_and_registers_nothing(): void
    {
        $payload = $this->payload(captcha: 'WRONG');

        $this->withSession(['local' => 'en', SessionKey::VENDOR_RECAPTCHA_KEY => self::EXPECTED_CAPTCHA])
            ->post(route('vendor.auth.registration.add'), $payload, ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertJsonStructure(['error'])
            ->assertJsonMissing(['status' => 1]);

        $this->assertDatabaseMissing('sellers', ['email' => $payload['email']]);
        Event::assertNotDispatched(VendorRegistrationEvent::class);
    }

    public function test_a_wrong_captcha_from_a_json_client_answers_json_and_registers_nothing(): void
    {
        $payload = $this->payload(captcha: 'WRONG');

        $this->withSession(['local' => 'en', SessionKey::VENDOR_RECAPTCHA_KEY => self::EXPECTED_CAPTCHA])
            ->post(route('vendor.auth.registration.add'), $payload, ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonStructure(['error']);

        $this->assertDatabaseMissing('sellers', ['email' => $payload['email']]);
        Event::assertNotDispatched(VendorRegistrationEvent::class);
    }

    public function test_an_ajax_registration_with_the_issued_captcha_registers_the_vendor(): void
    {
        $payload = $this->payload(captcha: self::EXPECTED_CAPTCHA);

        $this->withSession(['local' => 'en', SessionKey::VENDOR_RECAPTCHA_KEY => self::EXPECTED_CAPTCHA])
            ->post(route('vendor.auth.registration.add'), $payload, ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()
            ->assertJson(['status' => 1, 'redirectRoute' => route('vendor.auth.login')]);

        $this->assertDatabaseHas('sellers', ['email' => $payload['email']]);
        Event::assertDispatched(VendorRegistrationEvent::class);
    }

    public function test_a_plain_form_registration_with_the_issued_captcha_redirects_to_login_with_a_success_toast(): void
    {
        $payload = $this->payload(captcha: self::EXPECTED_CAPTCHA);

        $this->withSession(['local' => 'en', SessionKey::VENDOR_RECAPTCHA_KEY => self::EXPECTED_CAPTCHA])
            ->from(route('vendor.auth.registration.index'))
            ->post(route('vendor.auth.registration.add'), $payload)
            ->assertRedirect(route('vendor.auth.login'));

        $this->assertContains('success', $this->toastTypes());
        $this->assertDatabaseHas('sellers', ['email' => $payload['email']]);
        Event::assertDispatched(VendorRegistrationEvent::class);
    }

    private function toastTypes(): array
    {
        return collect(session(ToastMagic::SESSION_KEY, []))->pluck('type')->all();
    }

    private function payload(string $captcha): array
    {
        $suffix = Str::lower(Str::random(8));

        return [
            'f_name' => 'Captcha',
            'l_name' => 'Vendor',
            'phone' => '+8801'.random_int(100000000, 999999999),
            'email' => 'captcha-vendor-'.$suffix.'@example.test',
            'password' => 'Secret#123',
            'confirm_password' => 'Secret#123',
            'shop_name' => 'Store',
            'shop_address' => 'Street 1',
            'image' => UploadedFile::fake()->image('avatar.png'),
            'logo' => UploadedFile::fake()->image('logo.png'),
            'banner' => UploadedFile::fake()->image('banner.png'),
            'default_captcha_value' => $captcha,
        ];
    }
}

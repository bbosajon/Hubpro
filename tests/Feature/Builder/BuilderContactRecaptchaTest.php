<?php

namespace Tests\Feature\Builder;

use App\Builder\ContactProvider;
use App\Services\New\BusinessSettingService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BuilderContactRecaptchaTest extends TestCase
{
    use DatabaseTransactions;

    private const SITEVERIFY_URL = 'https://www.google.com/recaptcha/api/siteverify';

    private const SECRET_KEY = 'builder-contact-secret';

    private const TOKEN = 'builder-contact-token';

    private const VISITOR_IP = '203.0.113.7';

    protected function setUp(): void
    {
        parent::setUp();

        app(BusinessSettingService::class)->updateOrInsert(
            params: ['type' => 'recaptcha'],
            data: ['value' => json_encode(['status' => 1, 'site_key' => 'builder-contact-site', 'secret_key' => self::SECRET_KEY])],
        );

        $this->app['cache']->flush();
        RequestMemo::flush();
    }

    public function test_an_accepted_token_stores_the_message_after_verifying_with_google(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => true, 'score' => 0.9])]);
        $email = $this->visitorEmail();

        $result = app(ContactProvider::class)->submit(payload: $this->payload(email: $email, token: self::TOKEN));

        $this->assertSame(['success' => true], $result);
        $this->assertTrue(DB::table('contacts')->where('email', $email)->exists());
        Http::assertSent(fn (HttpRequest $request): bool => $request->url() === self::SITEVERIFY_URL
            && $request['secret'] === self::SECRET_KEY
            && $request['response'] === self::TOKEN
            && $request['remoteip'] === self::VISITOR_IP);
    }

    public function test_a_rejected_token_returns_the_recaptcha_error_and_stores_nothing(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::response(['success' => false, 'error-codes' => ['invalid-input-response']])]);

        $this->assertRecaptchaRejected(token: self::TOKEN);
    }

    public function test_an_unreachable_gateway_returns_the_recaptcha_error_and_stores_nothing(): void
    {
        Http::fake([self::SITEVERIFY_URL => Http::failedConnection('cURL error 28: Operation timed out')]);

        $this->assertRecaptchaRejected(token: self::TOKEN);
    }

    public function test_a_missing_token_is_rejected_without_calling_google(): void
    {
        Http::fake();

        $this->assertRecaptchaRejected(token: null);
        Http::assertNothingSent();
    }

    public function test_a_disabled_recaptcha_skips_verification(): void
    {
        app(BusinessSettingService::class)->updateOrInsert(params: ['type' => 'recaptcha'], data: ['value' => json_encode(['status' => 0])]);
        RequestMemo::flush();
        Http::fake();
        $email = $this->visitorEmail();

        $result = app(ContactProvider::class)->submit(payload: $this->payload(email: $email, token: null));

        $this->assertSame(['success' => true], $result);
        Http::assertNothingSent();
    }

    private function assertRecaptchaRejected(?string $token): void
    {
        $email = $this->visitorEmail();

        $result = app(ContactProvider::class)->submit(payload: $this->payload(email: $email, token: $token));

        $this->assertFalse($result['success']);
        $this->assertSame([['code' => 'recaptcha', 'message' => translate('ReCAPTCHA failed')]], $result['errors']);
        $this->assertFalse(DB::table('contacts')->where('email', $email)->exists());
    }

    private function payload(string $email, ?string $token): array
    {
        return [
            'name' => 'Visitor',
            'email' => $email,
            'subject' => 'Question',
            'message' => 'Hello',
            'recaptchaToken' => $token,
            'ip' => self::VISITOR_IP,
        ];
    }

    private function visitorEmail(): string
    {
        return 'builder-contact-'.random_int(1000, 999999).'@example.com';
    }
}

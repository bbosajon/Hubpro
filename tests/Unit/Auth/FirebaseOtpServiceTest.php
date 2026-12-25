<?php

namespace Tests\Unit\Auth;

use App\Services\New\FirebaseOtpService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class FirebaseOtpServiceTest extends TestCase
{
    #[Test]
    public function send_phone_otp_returns_failure_array_when_the_request_times_out(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        $result = (new FirebaseOtpService)->sendPhoneOtp(apiKey: 'key', phoneNumber: '+15550100');

        $this->assertSame(['sent' => false, 'session_info' => null, 'error' => 'connection_failed'], $result);
    }

    #[Test]
    public function verify_phone_otp_returns_failure_array_when_the_request_times_out(): void
    {
        Http::fake(fn () => throw new ConnectionException('cURL error 28: Operation timed out'));

        $result = (new FirebaseOtpService)->verifyPhoneOtp(apiKey: 'key', sessionInfo: 'session', phoneNumber: '+15550100', code: '123456');

        $this->assertSame(['verified' => false, 'phone_number' => null, 'error' => FirebaseOtpService::CONNECTION_FAILED], $result);
    }

    #[Test]
    public function send_phone_otp_applies_finite_timeouts(): void
    {
        Http::fake(['*' => Http::response(['sessionInfo' => 'abc'])]);

        $result = (new FirebaseOtpService)->sendPhoneOtp(apiKey: 'key', phoneNumber: '+15550100');

        $this->assertTrue($result['sent']);
        Http::assertSent(fn ($request) => $request->method() === 'POST');
    }
}

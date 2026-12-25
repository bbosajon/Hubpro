<?php

namespace Tests\Feature\Vendor;

use App\Enums\VendorStatus;
use App\Models\Seller;
use App\Services\New\RecaptchaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class VendorPanelLoginStatusMessageTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const PASSWORD = 'Right-pass-123';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->withoutMiddleware(ThrottleRequests::class);
        $this->mock(RecaptchaService::class, fn ($mock) => $mock->shouldReceive('usableSettings')->andReturnArg(0)->getMock()->shouldReceive('verifyChallenge')->andReturn([
            'verified' => true,
            'reason' => null,
            'challenge' => RecaptchaService::CHALLENGE_IMAGE,
        ]));
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public static function statuses(): array
    {
        return [
            'pending' => [VendorStatus::PENDING, 'Your account is in review. Please wait for admin approval'],
            'suspended' => [VendorStatus::SUSPENDED, 'Your account is suspended'],
            'rejected' => [VendorStatus::REJECTED, 'Your account has been rejected'],
        ];
    }

    #[Test]
    #[DataProvider('statuses')]
    public function each_unapproved_status_gets_its_own_message(string $status, string $message): void
    {
        $email = 'status-'.Str::random(8).'@example.com';
        Seller::query()->create([
            'f_name' => 'Status',
            'l_name' => 'Vendor',
            'phone' => '+1555'.random_int(1000000, 9999999),
            'email' => $email,
            'password' => bcrypt(self::PASSWORD),
            'status' => $status,
        ]);

        $this->withSession(['local' => 'en'])
            ->postJson('vendor/auth/login', ['email' => $email, 'password' => self::PASSWORD])
            ->assertStatus(422)
            ->assertJson(['message' => $message]);

        $this->assertGuest('seller');
    }
}

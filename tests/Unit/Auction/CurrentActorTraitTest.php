<?php

namespace Tests\Unit\Auction;

use App\Models\User;
use Illuminate\Foundation\Application;
use Laravel\Passport\Passport;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Traits\CurrentActorTrait;
use ReflectionProperty;
use Tests\TestCase;

class CurrentActorTraitTest extends TestCase
{
    private ReflectionProperty $consoleFlag;

    private ?bool $wasRunningInConsole;

    protected function setUp(): void
    {
        parent::setUp();

        $this->consoleFlag = new ReflectionProperty(Application::class, 'isRunningInConsole');
        $this->wasRunningInConsole = $this->consoleFlag->getValue($this->app);
        $this->consoleFlag->setValue($this->app, false);

        config(['passport.public_key' => null, 'passport.private_key' => null]);
        Passport::loadKeysFrom(storage_path('framework/testing/missing-passport-keys'));
    }

    protected function tearDown(): void
    {
        $this->consoleFlag->setValue($this->app, $this->wasRunningInConsole);
        Passport::loadKeysFrom(storage_path());

        parent::tearDown();
    }

    public function test_a_storefront_customer_is_resolved_without_passport_keys(): void
    {
        $customer = new User;
        $customer->id = 4242;
        $this->actingAs($customer, 'customer');

        $this->assertSame(['id' => 4242, 'type' => OwnerType::CUSTOMER], $this->actorResolver()->resolve(fallbackUserId: 4242, fallbackUserType: OwnerType::CUSTOMER));
    }

    public function test_a_guest_web_request_falls_back_without_passport_keys(): void
    {
        $this->assertSame(['id' => 7, 'type' => OwnerType::SELLER], $this->actorResolver()->resolve(fallbackUserId: 7, fallbackUserType: OwnerType::SELLER));
    }

    private function actorResolver(): object
    {
        return new class
        {
            use CurrentActorTrait;

            public function resolve(?int $fallbackUserId, ?string $fallbackUserType): array
            {
                return $this->currentActor(fallbackUserId: $fallbackUserId, fallbackUserType: $fallbackUserType);
            }
        };
    }
}

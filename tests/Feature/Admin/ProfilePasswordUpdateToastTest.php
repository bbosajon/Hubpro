<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use Devrabiul\ToastMagic\ToastMagic;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class ProfilePasswordUpdateToastTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const CURRENT_PASSWORD = 'Current#2026';

    private const NEW_PASSWORD = 'Changed#2026';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[Test]
    public function an_employee_changing_their_own_password_sees_a_neutral_success_message(): void
    {
        $employee = $this->requireFixture(Admin::query()->where('admin_role_id', '!=', 1)->where('status', 1)->orderBy('id')->first(), 'active employee');
        $employee->forceFill(['password' => bcrypt(self::CURRENT_PASSWORD)])->save();

        $this->actingAs($employee, 'admin')
            ->withSession(['local' => 'en'])
            ->from(route('admin.profile.update', ['id' => $employee->id]))
            ->patch(route('admin.profile.update', ['id' => $employee->id]), [
                'current_password' => self::CURRENT_PASSWORD,
                'password' => self::NEW_PASSWORD,
                'confirm_password' => self::NEW_PASSWORD,
            ])
            ->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $employee->refresh()->password));
        $this->assertSame(['Password updated successfully'], collect(session(ToastMagic::SESSION_KEY, []))->pluck('message')->all());
    }
}

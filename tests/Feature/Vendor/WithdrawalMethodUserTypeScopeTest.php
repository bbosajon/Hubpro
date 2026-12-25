<?php

namespace Tests\Feature\Vendor;

use App\Models\Admin;
use App\Services\New\WithdrawalMethodService;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class WithdrawalMethodUserTypeScopeTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        RequestMemo::flush();
    }

    public function test_the_vendor_screen_cannot_turn_off_a_customer_method(): void
    {
        $customerMethod = $this->createMethod(userType: WithdrawalMethodService::USER_TYPE_CUSTOMER);

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.people.vendors.withdraw-method.status-update'), ['id' => $customerMethod])
            ->assertOk()
            ->assertJsonPath('success', 0);

        $this->assertSame(1, (int) DB::table('withdrawal_methods')->where('id', $customerMethod)->value('is_active'));
    }

    public function test_the_customer_screen_cannot_turn_off_a_vendor_method(): void
    {
        $vendorMethod = $this->createMethod(userType: WithdrawalMethodService::USER_TYPE_VENDOR);

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.people.customer.withdraw-method.status-update'), ['id' => $vendorMethod])
            ->assertOk()
            ->assertJsonPath('success', 0);

        $this->assertSame(1, (int) DB::table('withdrawal_methods')->where('id', $vendorMethod)->value('is_active'));
    }

    public function test_each_screen_turns_off_its_own_method(): void
    {
        $vendorMethod = $this->createMethod(userType: WithdrawalMethodService::USER_TYPE_VENDOR);
        $customerMethod = $this->createMethod(userType: WithdrawalMethodService::USER_TYPE_CUSTOMER);

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.people.vendors.withdraw-method.status-update'), ['id' => $vendorMethod])
            ->assertJsonPath('success', 1);
        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.people.customer.withdraw-method.status-update'), ['id' => $customerMethod])
            ->assertJsonPath('success', 1);

        $this->assertSame(0, (int) DB::table('withdrawal_methods')->where('id', $vendorMethod)->value('is_active'));
        $this->assertSame(0, (int) DB::table('withdrawal_methods')->where('id', $customerMethod)->value('is_active'));
    }

    public function test_the_vendor_screen_cannot_delete_a_customer_method(): void
    {
        $customerMethod = $this->createMethod(userType: WithdrawalMethodService::USER_TYPE_CUSTOMER);

        $this->actingAs($this->admin(), 'admin')
            ->delete(route('admin.people.vendors.withdraw-method.delete', ['id' => $customerMethod]))
            ->assertRedirect(route('admin.people.vendors.withdraw-method.list'));

        $this->assertDatabaseHas('withdrawal_methods', ['id' => $customerMethod]);
    }

    public function test_the_customer_screen_cannot_delete_a_vendor_method_but_deletes_its_own(): void
    {
        $vendorMethod = $this->createMethod(userType: WithdrawalMethodService::USER_TYPE_VENDOR);
        $customerMethod = $this->createMethod(userType: WithdrawalMethodService::USER_TYPE_CUSTOMER);

        $this->actingAs($this->admin(), 'admin')
            ->delete(route('admin.people.customer.withdraw-method.delete', ['id' => $vendorMethod]))
            ->assertRedirect();
        $this->actingAs($this->admin(), 'admin')
            ->delete(route('admin.people.customer.withdraw-method.delete', ['id' => $customerMethod]))
            ->assertRedirect();

        $this->assertDatabaseHas('withdrawal_methods', ['id' => $vendorMethod]);
        $this->assertDatabaseMissing('withdrawal_methods', ['id' => $customerMethod]);
    }

    public function test_a_status_update_without_a_valid_id_is_refused_with_a_translated_message(): void
    {
        $vendorMethod = $this->createMethod(userType: WithdrawalMethodService::USER_TYPE_VENDOR);

        foreach ([[], ['id' => 'abc'], ['id' => 0]] as $payload) {
            $this->actingAs($this->admin(), 'admin')
                ->postJson(route('admin.people.vendors.withdraw-method.status-update'), $payload)
                ->assertUnprocessable()
                ->assertJsonPath('errors.0.message', translate('Choose a valid withdraw method'));
        }

        $this->assertSame(1, (int) DB::table('withdrawal_methods')->where('id', $vendorMethod)->value('is_active'));
    }

    public function test_an_unticked_switch_turns_the_method_off_and_a_ticked_one_turns_it_on(): void
    {
        $vendorMethod = $this->createMethod(userType: WithdrawalMethodService::USER_TYPE_VENDOR);

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.people.vendors.withdraw-method.status-update'), ['id' => $vendorMethod])
            ->assertJsonPath('success', 1);
        $this->assertSame(0, (int) DB::table('withdrawal_methods')->where('id', $vendorMethod)->value('is_active'));

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.people.vendors.withdraw-method.status-update'), ['id' => $vendorMethod, 'status' => '1'])
            ->assertJsonPath('success', 1);
        $this->assertSame(1, (int) DB::table('withdrawal_methods')->where('id', $vendorMethod)->value('is_active'));
    }

    private function createMethod(string $userType): int
    {
        return DB::table('withdrawal_methods')->insertGetId([
            'method_name' => 'Scope '.$userType.' '.Str::random(6),
            'method_fields' => json_encode([]),
            'is_default' => 0,
            'is_active' => 1,
            'vendor_status' => $userType === WithdrawalMethodService::USER_TYPE_VENDOR ? 1 : 0,
            'customer_status' => $userType === WithdrawalMethodService::USER_TYPE_CUSTOMER ? 1 : 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
    }
}

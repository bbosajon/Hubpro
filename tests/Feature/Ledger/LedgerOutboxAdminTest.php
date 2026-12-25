<?php

namespace Tests\Feature\Ledger;

use App\Models\Admin;
use App\Services\New\Ledger\LedgerOutboxService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\ContractTestCase;

class LedgerOutboxAdminTest extends ContractTestCase
{
    use AppliesHttpViewSettings;

    private const INDEX_ROUTE = 'admin.report.retail.transaction.ledger-outbox.index';

    private const LIMITED_ROLE_ID = 900961;

    private const LIMITED_ADMIN_ID = 900962;

    protected function setUp(): void
    {
        parent::setUp();

        $this->applyHttpViewSettings();
    }

    #[Test]
    public function the_page_is_guarded_by_the_admin_guard_and_the_finance_report_permission(): void
    {
        $middleware = Route::getRoutes()->getByName(self::INDEX_ROUTE)?->gatherMiddleware() ?? [];

        $this->assertContains('admin', $middleware);
        $this->assertContains('module:reports.finance', $middleware);
        $this->actingAs($this->employeeWith(permissions: ['reports.operations']), 'admin')->get(route(self::INDEX_ROUTE))->assertRedirect();
    }

    #[Test]
    public function the_page_lists_stuck_entries_only(): void
    {
        $this->outboxRow(sourceId: '7101', attempts: LedgerOutboxService::STUCK_ATTEMPTS, error: 'stuck journal reason');
        $this->outboxRow(sourceId: '7102', attempts: 1, error: 'fresh failure reason');
        $this->outboxRow(sourceId: '7103', attempts: LedgerOutboxService::STUCK_ATTEMPTS + 2, error: 'posted journal reason', postedAt: now());

        $response = $this->actingAs($this->superAdmin(), 'admin')->withSession(['local' => 'en'])->get(route(self::INDEX_ROUTE));

        $response->assertOk()
            ->assertSee('Stuck ledger posts')
            ->assertSee('stuck journal reason')
            ->assertDontSee('fresh failure reason')
            ->assertDontSee('posted journal reason');
    }

    private function outboxRow(string $sourceId, int $attempts, string $error, mixed $postedAt = null): void
    {
        DB::table('ledger_outbox')->insert([
            'observer' => 'App\\Observers\\Ledger\\OrderLedgerObserver',
            'event' => 'order',
            'source_id' => $sourceId,
            'idempotency_key' => 'order:'.$sourceId,
            'payload' => '[]',
            'revision' => 1,
            'attempts' => $attempts,
            'last_error' => $error,
            'next_attempt_at' => now()->addHour(),
            'posted_at' => $postedAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function superAdmin(): Admin
    {
        return Admin::query()->where('admin_role_id', 1)->orderBy('id')->first()
            ?? Admin::query()->findOrFail(DB::table('admins')->insertGetId([
                'name' => 'Ledger Outbox Admin', 'email' => 'ledger.outbox.admin@example.test', 'password' => bcrypt('password'),
                'admin_role_id' => 1, 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]));
    }

    private function employeeWith(array $permissions): Admin
    {
        DB::table('admin_roles')->updateOrInsert(
            ['id' => self::LIMITED_ROLE_ID],
            ['name' => 'Ledger outbox role', 'status' => 1, 'module_access' => json_encode($permissions)],
        );
        DB::table('admins')->updateOrInsert(
            ['id' => self::LIMITED_ADMIN_ID],
            [
                'name' => 'Ledger outbox employee',
                'email' => 'ledger.outbox.employee@example.test',
                'phone' => '0123456781',
                'password' => bcrypt('password'),
                'admin_role_id' => self::LIMITED_ROLE_ID,
                'status' => 1,
            ],
        );

        return Admin::query()->findOrFail(self::LIMITED_ADMIN_ID);
    }
}

<?php

namespace Tests\Feature\Payment;

use App\Models\Admin;
use App\Services\New\PaymentRequestService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\ContractTestCase;

class UnappliedPaymentAdminTest extends ContractTestCase
{
    use AppliesHttpViewSettings;

    private const INDEX_ROUTE = 'admin.report.retail.transaction.unapplied-payments.index';

    private const MARK_REFUNDED_ROUTE = 'admin.report.retail.transaction.unapplied-payments.mark-refunded';

    private const LIMITED_ROLE_ID = 900951;

    private const LIMITED_ADMIN_ID = 900952;

    protected function setUp(): void
    {
        parent::setUp();

        $this->applyHttpViewSettings();
    }

    #[Test]
    public function both_routes_are_guarded_by_the_admin_guard_and_the_finance_report_permission(): void
    {
        foreach ([self::INDEX_ROUTE, self::MARK_REFUNDED_ROUTE] as $routeName) {
            $middleware = Route::getRoutes()->getByName($routeName)?->gatherMiddleware() ?? [];

            $this->assertContains('admin', $middleware, $routeName);
            $this->assertContains('module:reports.finance', $middleware, $routeName);
        }

        $this->assertContains('POST', Route::getRoutes()->getByName(self::MARK_REFUNDED_ROUTE)->methods());
    }

    #[Test]
    public function the_list_shows_flagged_paid_payments_and_hides_the_rest(): void
    {
        $flagged = $this->paymentRequest(transactionId: 'unapplied-flagged-'.Str::random(6), reason: PaymentRequestService::UNAPPLIED_MISSING_REFERENCE, payerName: 'Flagged Payer');
        $plain = $this->paymentRequest(transactionId: 'unapplied-plain-'.Str::random(6), reason: null);

        $response = $this->actingAs($this->superAdmin(), 'admin')->withSession(['local' => 'en'])->get(route(self::INDEX_ROUTE));

        $response->assertOk();
        $response->assertSee('Unapplied gateway payments');
        $response->assertSee($flagged);
        $response->assertSee('Flagged Payer');
        $response->assertSee('Claim payment');
        $response->assertSee('Auction or payer reference missing');
        $response->assertSee('Mark refunded');
        $response->assertDontSee($plain);
        $response->assertSee('<a class="v2-nav-item v2-is-active" data-item="unapplied-payments" href="'.route(self::INDEX_ROUTE).'">', false);
    }

    #[Test]
    public function the_list_searches_by_payment_request_id_or_transaction_id(): void
    {
        $first = $this->paymentRequest(transactionId: 'unapplied-first-'.Str::random(6), reason: PaymentRequestService::UNAPPLIED_ADDON_UNPUBLISHED);
        $second = $this->paymentRequest(transactionId: 'unapplied-second-'.Str::random(6), reason: PaymentRequestService::UNAPPLIED_ADDON_UNPUBLISHED);
        $admin = $this->superAdmin();
        $secondTransactionId = DB::table('payment_requests')->where('id', $second)->value('transaction_id');

        $byTransaction = $this->actingAs($admin, 'admin')->withSession(['local' => 'en'])->get(route(self::INDEX_ROUTE, ['searchValue' => $secondTransactionId]));
        $byId = $this->actingAs($admin, 'admin')->withSession(['local' => 'en'])->get(route(self::INDEX_ROUTE, ['searchValue' => $first]));

        $byTransaction->assertOk()->assertSee($second)->assertDontSee($first);
        $byId->assertOk()->assertSee($first)->assertDontSee($second);
    }

    #[Test]
    public function the_refund_status_filter_separates_awaiting_and_refunded_payments(): void
    {
        $awaiting = $this->paymentRequest(transactionId: 'unapplied-awaiting-'.Str::random(6), reason: PaymentRequestService::UNAPPLIED_ADDON_UNPUBLISHED);
        $refunded = $this->paymentRequest(transactionId: 'unapplied-refunded-'.Str::random(6), reason: PaymentRequestService::UNAPPLIED_ADDON_UNPUBLISHED);
        $admin = $this->superAdmin();
        DB::table('payment_requests')->where('id', $refunded)->update([
            'unapplied_refunded_at' => now(),
            'unapplied_refunded_by' => $admin->id,
            'unapplied_refund_reference' => 'FILTER-REF-1',
        ]);

        $awaitingList = $this->actingAs($admin, 'admin')->withSession(['local' => 'en'])
            ->get(route(self::INDEX_ROUTE, [PaymentRequestService::FILTER_REFUND_STATUS => PaymentRequestService::REFUND_STATUS_AWAITING]));
        $refundedList = $this->actingAs($admin, 'admin')->withSession(['local' => 'en'])
            ->get(route(self::INDEX_ROUTE, [PaymentRequestService::FILTER_REFUND_STATUS => PaymentRequestService::REFUND_STATUS_REFUNDED]));

        $awaitingList->assertOk()->assertSee($awaiting)->assertDontSee($refunded);
        $refundedList->assertOk()->assertSee($refunded)->assertSee('FILTER-REF-1')->assertDontSee($awaiting);
    }

    #[Test]
    public function an_unknown_refund_status_is_rejected(): void
    {
        $this->actingAs($this->superAdmin(), 'admin')->withSession(['local' => 'en'])
            ->get(route(self::INDEX_ROUTE, [PaymentRequestService::FILTER_REFUND_STATUS => 'everything']))
            ->assertRedirect()
            ->assertSessionHasErrors(PaymentRequestService::FILTER_REFUND_STATUS);
    }

    #[Test]
    public function marking_refunded_stores_when_who_and_the_reference_and_a_second_mark_is_refused(): void
    {
        $id = $this->paymentRequest(transactionId: 'unapplied-mark-'.Str::random(6), reason: PaymentRequestService::UNAPPLIED_ADDON_UNPUBLISHED);
        $admin = $this->superAdmin();
        $journalsBefore = DB::table('ledger_journals')->count();

        $first = $this->actingAs($admin, 'admin')->withSession(['local' => 'en'])->post(route(self::MARK_REFUNDED_ROUTE), ['id' => $id, 'refund_reference' => 'BANK-REF-1']);
        $second = $this->actingAs($admin, 'admin')->withSession(['local' => 'en'])->post(route(self::MARK_REFUNDED_ROUTE), ['id' => $id, 'refund_reference' => 'BANK-REF-2']);

        $first->assertRedirect()->assertSessionHasNoErrors();
        $second->assertRedirect()->assertSessionHasNoErrors();
        $stored = DB::table('payment_requests')->where('id', $id)->first();
        $this->assertNotNull($stored->unapplied_refunded_at);
        $this->assertSame((int) $admin->id, (int) $stored->unapplied_refunded_by);
        $this->assertSame('BANK-REF-1', $stored->unapplied_refund_reference);
        $this->assertSame($journalsBefore, DB::table('ledger_journals')->count());
    }

    #[Test]
    public function the_refund_reference_is_required(): void
    {
        $id = $this->paymentRequest(transactionId: 'unapplied-required-'.Str::random(6), reason: PaymentRequestService::UNAPPLIED_MISSING_REFERENCE);

        $this->actingAs($this->superAdmin(), 'admin')->withSession(['local' => 'en'])
            ->post(route(self::MARK_REFUNDED_ROUTE), ['id' => $id, 'refund_reference' => ''])
            ->assertRedirect()
            ->assertSessionHasErrors('refund_reference');

        $this->assertNull(DB::table('payment_requests')->where('id', $id)->value('unapplied_refunded_at'));
    }

    #[Test]
    public function a_payment_that_is_not_flagged_or_not_paid_cannot_be_marked_refunded(): void
    {
        $notFlagged = $this->paymentRequest(transactionId: 'unapplied-none-'.Str::random(6), reason: null);
        $unpaid = $this->paymentRequest(transactionId: 'unapplied-unpaid-'.Str::random(6), reason: PaymentRequestService::UNAPPLIED_MISSING_REFERENCE, isPaid: false);
        $admin = $this->superAdmin();

        foreach ([$notFlagged, $unpaid] as $id) {
            $this->actingAs($admin, 'admin')->withSession(['local' => 'en'])
                ->post(route(self::MARK_REFUNDED_ROUTE), ['id' => $id, 'refund_reference' => 'BANK-REF-X'])
                ->assertRedirect();

            $this->assertNull(DB::table('payment_requests')->where('id', $id)->value('unapplied_refunded_at'));
        }

        $this->assertFalse(app(PaymentRequestService::class)->markUnappliedRefunded(id: $notFlagged, refundedBy: (int) $admin->id, refundReference: 'BANK-REF-Y'));
        $this->assertFalse(app(PaymentRequestService::class)->markUnappliedRefunded(id: $unpaid, refundedBy: (int) $admin->id, refundReference: 'BANK-REF-Y'));
    }

    #[Test]
    public function an_employee_without_the_finance_report_permission_is_refused(): void
    {
        $id = $this->paymentRequest(transactionId: 'unapplied-denied-'.Str::random(6), reason: PaymentRequestService::UNAPPLIED_ADDON_UNPUBLISHED);
        $employee = $this->employeeWith(permissions: ['reports.operations']);

        $list = $this->actingAs($employee, 'admin')->withSession(['local' => 'en'])->get(route(self::INDEX_ROUTE));
        $mark = $this->actingAs($employee, 'admin')->withSession(['local' => 'en'])->post(route(self::MARK_REFUNDED_ROUTE), ['id' => $id, 'refund_reference' => 'BANK-REF-DENIED']);

        $this->assertContains($list->getStatusCode(), [302, 403]);
        $list->assertDontSee($id);
        $mark->assertRedirect();
        $this->assertNull(DB::table('payment_requests')->where('id', $id)->value('unapplied_refunded_at'));
    }

    #[Test]
    public function an_employee_with_the_finance_report_permission_can_mark_refunded(): void
    {
        $id = $this->paymentRequest(transactionId: 'unapplied-granted-'.Str::random(6), reason: PaymentRequestService::UNAPPLIED_ADDON_UNPUBLISHED);
        $employee = $this->employeeWith(permissions: ['reports.finance']);

        $this->actingAs($employee, 'admin')->withSession(['local' => 'en'])->get(route(self::INDEX_ROUTE))->assertOk()->assertSee($id);
        $this->actingAs($employee, 'admin')->withSession(['local' => 'en'])
            ->post(route(self::MARK_REFUNDED_ROUTE), ['id' => $id, 'refund_reference' => 'BANK-REF-GRANTED'])
            ->assertRedirect();

        $this->assertSame(self::LIMITED_ADMIN_ID, (int) DB::table('payment_requests')->where('id', $id)->value('unapplied_refunded_by'));
    }

    private function paymentRequest(string $transactionId, ?string $reason, bool $isPaid = true, string $payerName = 'Unapplied Payer'): string
    {
        $id = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $id,
            'payer_id' => '7',
            'payment_amount' => 75,
            'success_hook' => PaymentRequestService::HOOK_AUCTION_CLAIM,
            'failure_hook' => 'auction_claim_payment_fail',
            'transaction_id' => $transactionId,
            'currency_code' => 'USD',
            'payment_method' => 'stripe',
            'additional_data' => json_encode(['auction_product_id' => 10]),
            'payer_information' => json_encode(['name' => $payerName, 'email' => 'payer@example.test', 'phone' => '0123456789', 'address' => '']),
            'is_paid' => $isPaid ? 1 : 0,
            'unapplied_reason' => $reason,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function superAdmin(): Admin
    {
        return Admin::query()->where('admin_role_id', 1)->orderBy('id')->first()
            ?? Admin::query()->findOrFail(DB::table('admins')->insertGetId([
                'name' => 'Unapplied Payment Admin', 'email' => 'unapplied.payment.admin@example.test', 'password' => bcrypt('password'),
                'admin_role_id' => 1, 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]));
    }

    private function employeeWith(array $permissions): Admin
    {
        DB::table('admin_roles')->updateOrInsert(
            ['id' => self::LIMITED_ROLE_ID],
            ['name' => 'Unapplied payment role', 'status' => 1, 'module_access' => json_encode($permissions)],
        );
        DB::table('admins')->updateOrInsert(
            ['id' => self::LIMITED_ADMIN_ID],
            [
                'name' => 'Unapplied payment employee',
                'email' => 'unapplied.payment.employee@example.test',
                'phone' => '0123456780',
                'password' => bcrypt('password'),
                'admin_role_id' => self::LIMITED_ROLE_ID,
                'status' => 1,
            ],
        );

        return Admin::query()->findOrFail(self::LIMITED_ADMIN_ID);
    }
}

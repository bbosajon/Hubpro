<?php

namespace Tests\Feature\Payment;

use App\Http\Controllers\Payment_Methods\RazorPayController;
use App\Models\Admin;
use App\Services\New\PaymentRequestGuardService;
use App\Services\New\PaymentRequestService;
use App\Traits\Processor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\Feature\Concerns\AppliesHttpViewSettings;
use Tests\Feature\Contract\ContractTestCase;

class SuccessHookUnavailableTest extends ContractTestCase
{
    use AppliesHttpViewSettings;

    private const UNLOADED_HOOK = 'zz_unloaded_module_payment_success';

    protected function setUp(): void
    {
        parent::setUp();

        $this->applyHttpViewSettings();
    }

    #[Test]
    public function a_verified_settlement_whose_hook_is_unloaded_is_claimed_paid_and_marked_unapplied(): void
    {
        $paymentRequestId = $this->unpaidRequest(successHook: self::UNLOADED_HOOK);

        $outcome = app(PaymentRequestGuardService::class)->settleVerifiedPaymentRequest(
            paymentRequestId: $paymentRequestId,
            paymentMethod: 'stripe',
            transactionId: 'hook-missing-'.Str::random(6),
            beforeHook: fn () => null,
        );

        $this->assertSame(PaymentRequestService::UNAPPLIED_HOOK_UNAVAILABLE, $outcome['reason']);
        $this->assertNotNull($outcome['paymentRequest']);
        $this->assertSame(1, (int) DB::table('payment_requests')->where('id', $paymentRequestId)->value('is_paid'));
        $this->assertSame(PaymentRequestService::UNAPPLIED_HOOK_UNAVAILABLE, DB::table('payment_requests')->where('id', $paymentRequestId)->value('unapplied_reason'));
    }

    #[Test]
    public function a_gateway_callback_for_an_unpublished_wholesale_module_lands_as_unapplied(): void
    {
        $this->assertFalse(function_exists('zz_unpublished_wholesale_payment_success'));
        $paymentRequestId = $this->unpaidRequest(successHook: 'zz_unpublished_wholesale_payment_success');

        (new ReflectionMethod(RazorPayController::class, 'claimAndRunSuccessHook'))->invoke(app(RazorPayController::class), $paymentRequestId, 'pay_'.Str::random(10));

        $this->assertSame(1, (int) DB::table('payment_requests')->where('id', $paymentRequestId)->value('is_paid'));
        $this->assertSame(PaymentRequestService::UNAPPLIED_HOOK_UNAVAILABLE, DB::table('payment_requests')->where('id', $paymentRequestId)->value('unapplied_reason'));
    }

    #[Test]
    public function a_loaded_hook_runs_and_leaves_no_unapplied_reason(): void
    {
        $paymentRequestId = $this->unpaidRequest(successHook: 'add_fund_to_wallet_success');
        DB::table('payment_requests')->where('id', $paymentRequestId)->update(['is_paid' => 1]);

        $this->assertNull(app(PaymentRequestService::class)->applySuccessHook(paymentRequest: app(PaymentRequestService::class)->find(id: $paymentRequestId)));
        $this->assertNull(DB::table('payment_requests')->where('id', $paymentRequestId)->value('unapplied_reason'));
    }

    #[Test]
    public function a_payment_whose_hook_is_unavailable_answers_with_the_review_notice(): void
    {
        $paymentRequestId = $this->unpaidRequest(successHook: self::UNLOADED_HOOK);
        DB::table('payment_requests')->where('id', $paymentRequestId)->update(['is_paid' => 1, 'unapplied_reason' => PaymentRequestService::UNAPPLIED_HOOK_UNAVAILABLE, 'transaction_id' => 'review-'.Str::random(6)]);
        $responder = new class
        {
            use Processor;
        };

        $redirect = $responder->payment_response(payment_info: app(PaymentRequestService::class)->find(id: $paymentRequestId), payment_flag: 'success');

        $this->assertStringContainsString('review=1', $redirect->getTargetUrl());

        $this->withSession(['local' => 'en'])
            ->get(route('web-payment-success', ['flag' => 'success', 'review' => 1]))
            ->assertRedirect(route('home'));
    }

    #[Test]
    public function a_settled_payment_has_no_review_flag(): void
    {
        $paymentRequestId = $this->unpaidRequest(successHook: 'add_fund_to_wallet_success');
        DB::table('payment_requests')->where('id', $paymentRequestId)->update(['is_paid' => 1, 'transaction_id' => 'settled-'.Str::random(6)]);
        $responder = new class
        {
            use Processor;
        };

        $redirect = $responder->payment_response(payment_info: app(PaymentRequestService::class)->find(id: $paymentRequestId), payment_flag: 'success');

        $this->assertStringNotContainsString('review=1', $redirect->getTargetUrl());
    }

    #[Test]
    public function no_core_gateway_controller_calls_a_success_hook_directly(): void
    {
        foreach (File::files(app_path('Http/Controllers/Payment_Methods')) as $file) {
            $this->assertDoesNotMatchRegularExpression('/call_user_func\([^)]*success_hook/', $file->getContents(), $file->getFilename());
        }
    }

    #[Test]
    public function the_unapplied_page_names_the_hook_unavailable_reason(): void
    {
        $paymentRequestId = $this->unpaidRequest(successHook: self::UNLOADED_HOOK);
        DB::table('payment_requests')->where('id', $paymentRequestId)->update(['is_paid' => 1, 'unapplied_reason' => PaymentRequestService::UNAPPLIED_HOOK_UNAVAILABLE]);

        $this->actingAs($this->superAdmin(), 'admin')->withSession(['local' => 'en'])
            ->get(route('admin.report.retail.transaction.unapplied-payments.index'))
            ->assertOk()
            ->assertSee('Payment received while its module was turned off');
    }

    #[Test]
    public function recent_unpaid_module_payments_count_as_in_progress(): void
    {
        $service = app(PaymentRequestService::class);
        DB::table('payment_requests')->where('success_hook', PaymentRequestService::HOOK_WHOLESALE_PAYMENT)->where('is_paid', 0)->delete();

        $this->assertFalse($service->hasPaymentsInProgressForModule(moduleName: 'Wholesale'));

        $stale = $this->unpaidRequest(successHook: PaymentRequestService::HOOK_WHOLESALE_PAYMENT);
        DB::table('payment_requests')->where('id', $stale)->update(['created_at' => now()->subHours(PaymentRequestService::PAYMENTS_IN_PROGRESS_WINDOW_HOURS + 1)]);
        $paid = $this->unpaidRequest(successHook: PaymentRequestService::HOOK_WHOLESALE_PAYMENT);
        DB::table('payment_requests')->where('id', $paid)->update(['is_paid' => 1]);

        $this->assertFalse($service->hasPaymentsInProgressForModule(moduleName: 'Wholesale'));

        $this->unpaidRequest(successHook: PaymentRequestService::HOOK_WHOLESALE_PAYMENT);

        $this->assertTrue($service->hasPaymentsInProgressForModule(moduleName: 'Wholesale'));
        $this->assertFalse($service->hasPaymentsInProgressForModule(moduleName: 'Auction'));
        $this->assertFalse($service->hasPaymentsInProgressForModule(moduleName: 'Blog'));
    }

    private function unpaidRequest(string $successHook): string
    {
        $id = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $id,
            'payer_id' => '7',
            'payment_amount' => 30,
            'success_hook' => $successHook,
            'failure_hook' => 'zz_failure_hook',
            'currency_code' => 'USD',
            'payment_method' => 'razor_pay',
            'additional_data' => json_encode([]),
            'payer_information' => json_encode(['name' => 'Hook Payer']),
            'is_paid' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    private function superAdmin(): Admin
    {
        return Admin::query()->where('admin_role_id', 1)->orderBy('id')->first()
            ?? Admin::query()->findOrFail(DB::table('admins')->insertGetId([
                'name' => 'Hook Admin', 'email' => 'hook.unavailable.admin@example.test', 'password' => bcrypt('password'),
                'admin_role_id' => 1, 'status' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]));
    }
}

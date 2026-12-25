<?php

namespace Tests\Feature\Wallet;

use App\Http\Middleware\CollapseResponseWhitespaceMiddleware;
use App\Http\Middleware\CompressResponseMiddleware;
use App\Models\Admin;
use App\Models\User;
use App\Services\New\WalletTransactionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\View;
use Nwidart\Modules\Json;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

#[RunTestsInSeparateProcesses]
class AdminWalletReportReferenceTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const STUB_VIEW_ROOT = __DIR__.'/../../../storage/framework/testing/admin-wallet-reference-views';

    private const STUB_LAYOUT = 'layouts/admin/app';

    private const ADMIN_REFERENCE = 'QA-FS a fund_note 1';

    protected function setUp(): void
    {
        @class_exists(Json::class);
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->rememberLanguageFiles();
        $this->stubAdminLayout();
        $this->withoutMiddleware([CollapseResponseWhitespaceMiddleware::class, CompressResponseMiddleware::class]);
    }

    protected function tearDown(): void
    {
        if (is_file(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php')) {
            unlink(self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php');
        }

        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    #[Test]
    public function the_admin_add_fund_reference_is_printed_exactly_as_stored(): void
    {
        $customer = $this->customer();
        $this->transaction(customer: $customer, type: WalletTransactionService::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN, reference: self::ADMIN_REFERENCE);
        $this->transaction(customer: $customer, type: WalletTransactionService::TRANSACTION_TYPE_ADD_FUND, reference: 'add_funds_to_wallet');

        $response = $this->actingAs($this->admin(), 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.people.customer.wallet.report', ['customer_id' => $customer->id]))
            ->assertOk();

        $labels = collect($response->viewData('transactions')->items())->pluck('reference_label', 'transaction_type')->all();

        $this->assertSame(self::ADMIN_REFERENCE, $labels[WalletTransactionService::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN]);
        $this->assertSame('Add funds to wallet', $labels[WalletTransactionService::TRANSACTION_TYPE_ADD_FUND]);
        $response->assertSee(self::ADMIN_REFERENCE);
        $this->assertDoesNotMatchRegularExpression('/<td class="text-capitalize">\s*'.preg_quote(self::ADMIN_REFERENCE, '/').'/', $response->getContent());
    }

    #[Test]
    public function the_transaction_type_filter_does_not_offer_opening_balance_but_rows_keep_its_label(): void
    {
        $response = $this->actingAs($this->admin(), 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.people.customer.wallet.report'))
            ->assertOk();

        $this->assertArrayNotHasKey(WalletTransactionService::TRANSACTION_TYPE_OPENING_BALANCE, $response->viewData('filterTransactionTypes'));
        $this->assertArrayHasKey(WalletTransactionService::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN, $response->viewData('filterTransactionTypes'));
        $this->assertSame('Opening balance', $response->viewData('transactionTypes')[WalletTransactionService::TRANSACTION_TYPE_OPENING_BALANCE]);
        $this->assertStringNotContainsString('<option value="'.WalletTransactionService::TRANSACTION_TYPE_OPENING_BALANCE.'"', $response->getContent());
    }

    #[Test]
    public function system_references_are_shown_translated_and_admin_text_as_stored(): void
    {
        $customer = $this->customer();
        $this->transaction(customer: $customer, type: WalletTransactionService::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN, reference: 'earned_by_referral');
        $this->transaction(customer: $customer, type: WalletTransactionService::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN, reference: 'add_fund_by_admin');
        $this->transaction(customer: $customer, type: WalletTransactionService::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN, reference: self::ADMIN_REFERENCE);
        $this->transaction(customer: $customer, type: WalletTransactionService::TRANSACTION_TYPE_ADD_FUND, reference: 'point_to_wallet');
        $this->transaction(customer: $customer, type: WalletTransactionService::TRANSACTION_TYPE_ADD_FUND, reference: 'order_refund');

        $response = $this->actingAs($this->admin(), 'admin')
            ->withSession(['local' => 'en'])
            ->get(route('admin.people.customer.wallet.report', ['customer_id' => $customer->id]))
            ->assertOk();

        $labels = collect($response->viewData('transactions')->items())->pluck('reference_label')->all();

        $this->assertContains(translate('Earned by referral'), $labels);
        $this->assertContains(translate('Add fund by admin'), $labels);
        $this->assertContains(translate('Point to wallet'), $labels);
        $this->assertContains(translate('Order refund'), $labels);
        $this->assertContains(self::ADMIN_REFERENCE, $labels);
        $this->assertNotContains('add_fund_by_admin', $labels);
    }

    #[Test]
    public function the_service_tells_admin_written_text_from_system_keys(): void
    {
        $service = app(WalletTransactionService::class);

        $this->assertTrue($service->isAdminWrittenReference(transactionType: WalletTransactionService::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN, reference: self::ADMIN_REFERENCE));
        $this->assertFalse($service->isAdminWrittenReference(transactionType: WalletTransactionService::TRANSACTION_TYPE_ADD_FUND_BY_ADMIN, reference: 'earned_by_referral'));
        $this->assertFalse($service->isAdminWrittenReference(transactionType: WalletTransactionService::TRANSACTION_TYPE_ADD_FUND, reference: self::ADMIN_REFERENCE));
    }

    private function transaction(User $customer, string $type, string $reference): void
    {
        app(WalletTransactionService::class)->createWalletEntry(
            customerId: $customer->id,
            currentBalance: 0,
            amount: 10,
            transactionType: $type,
            reference: $reference,
            isAmountInUsd: true,
        );
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'master admin');
    }

    private function customer(): User
    {
        return User::query()->create([
            'f_name' => 'Wallet',
            'l_name' => 'Reference',
            'phone' => '0150000'.random_int(1000, 9999),
            'email' => 'wallet-reference-'.random_int(1000, 999999).'@example.com',
            'password' => bcrypt('12345678'),
            'is_active' => 1,
        ]);
    }

    private function stubAdminLayout(): void
    {
        $path = self::STUB_VIEW_ROOT.'/'.self::STUB_LAYOUT.'.blade.php';

        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, "@yield('content')@stack('script')");

        View::getFinder()->prependLocation(self::STUB_VIEW_ROOT);
        View::getFinder()->flush();
    }
}

<?php

namespace Tests\Feature\Security;

use App\Models\Admin;
use App\Services\New\MailService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Modules\AI\app\Exceptions\ValidationException;
use Modules\AI\app\Services\New\AIContentGeneratorService;
use Modules\AI\app\Traits\ReportsGenerationFailure;
use Modules\Courier\app\Exceptions\CourierException;
use Modules\Courier\app\Http\Controllers\RestAPI\v6\Seller\CourierDispatchController;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;
use TypeError;

class ErrorLeakageTest extends TestCase
{
    use DatabaseTransactions;

    private const SECRET = 'secret-detail-123';

    private const TAX_NAME = 'Leakage fixture tax';

    private function adminAccount(): Admin
    {
        DB::table('admins')->insertOrIgnore([
            'id' => 1,
            'name' => 'Leakage master admin',
            'email' => 'leakage-master-admin@example.test',
            'password' => bcrypt('leakage-master-admin'),
            'admin_role_id' => 1,
            'status' => 1,
        ]);

        return Admin::query()->findOrFail(1);
    }

    private function spyLog(): void
    {
        Log::spy();
    }

    private function assertLogged(): void
    {
        Log::shouldHaveReceived('error')->withArgs(
            fn (string $message, array $context = []): bool => isset($context['exception'])
                && $context['exception']->getMessage() === self::SECRET
        )->atLeast()->once();
    }

    #[Test]
    public function the_ai_admin_product_endpoint_hides_an_unexpected_exception(): void
    {
        $this->spyLog();
        $this->mock(AIContentGeneratorService::class)
            ->shouldReceive('generateContent')
            ->andThrow(new RuntimeException(self::SECRET));

        $response = $this->actingAs($this->adminAccount(), 'admin')
            ->postJson(route('admin.retail.product.title-auto-fill'), ['name' => 'Phone', 'langCode' => 'en']);

        $this->assertStringNotContainsString(self::SECRET, $response->getContent());
        $response->assertStatus(500)->assertJsonPath('success', false);
        $this->assertLogged();
    }

    #[Test]
    public function the_test_mail_result_hides_the_transport_error(): void
    {
        $this->spyLog();
        Mail::shouldReceive('to')->andThrow(new RuntimeException(self::SECRET));

        $result = app(MailService::class)->sendTestMail(email: 'nobody@example.test');

        $this->assertFalse($result['sent']);
        $this->assertStringNotContainsString(self::SECRET, (string) $result['error']);
        $this->assertLogged();
    }

    #[Test]
    public function the_seller_courier_failure_response_shows_the_module_authored_message(): void
    {
        $controller = app(CourierDispatchController::class);
        $failed = new ReflectionMethod($controller, 'failed');

        $response = $failed->invoke($controller, new CourierException('Select a delivery district'), 422);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertSame('Select a delivery district', $response->getData(true)['message']);
    }

    #[Test]
    public function the_seller_courier_failure_response_never_wraps_a_foreign_exception(): void
    {
        $controller = app(CourierDispatchController::class);
        $failed = new ReflectionMethod($controller, 'failed');

        try {
            $failed->invoke($controller, new RuntimeException(self::SECRET), 422);
            $this->fail('A foreign exception must not be turned into a response body.');
        } catch (TypeError $error) {
            $this->assertStringNotContainsString(self::SECRET, $error->getMessage());
        }
    }

    #[Test]
    public function the_tax_setup_saves_with_valid_input_and_ignores_extra_fields(): void
    {
        $admin = $this->adminAccount();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.settings.vat-tax.store'), [
                'business_module' => 'retail',
                'name' => self::TAX_NAME,
                'tax_rate' => '7.5',
                'status' => '1',
                'is_default' => '0',
                'id' => 999999,
            ])
            ->assertSessionHasNoErrors();

        $tax = DB::table('taxes')->where('name', self::TAX_NAME)->first();
        $this->assertNotNull($tax);
        $this->assertSame(1, (int) $tax->is_active);
        $this->assertNotSame(999999, (int) $tax->id);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.settings.vat-tax.update'), [
                'id' => $tax->id,
                'name' => self::TAX_NAME,
                'tax_rate' => '9',
                'status' => '1',
            ])
            ->assertSessionHasNoErrors();

        $this->assertEquals(9, DB::table('taxes')->where('id', $tax->id)->value('tax_rate'));

        $setupId = DB::table('system_tax_setups')->insertGetId([
            'tax_type' => 'order_wise',
            'tax_payer' => 'vendor',
            'business_module' => 'retail',
            'is_default' => 1,
            'is_active' => 1,
            'is_included' => 0,
        ]);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.settings.vat-tax.system-tax-vat-store'), [
                'id' => $setupId,
                'tax_status' => 'exclude',
                'tax_type' => 'order_wise',
                'tax_ids' => [(string) $tax->id],
                'is_included' => 1,
                'business_module' => 'wholesale',
            ])
            ->assertSessionHasNoErrors();

        $setup = DB::table('system_tax_setups')->where('id', $setupId)->first();
        $this->assertSame('order_wise', $setup->tax_type);
        $this->assertSame('retail', $setup->business_module);
        $this->assertSame(0, (int) $setup->is_included);
        $this->assertEquals([$tax->id], json_decode($setup->tax_ids, true));
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    #[Test]
    public function a_framework_invalid_argument_exception_is_not_reflected_but_a_field_validation_message_is(): void
    {
        $this->spyLog();
        $reporter = new class
        {
            use ReportsGenerationFailure;

            public function message(\Throwable $exception): string
            {
                return $this->getPublicFailureMessage($exception);
            }
        };

        $framework = new \InvalidArgumentException('View [secret-detail-123] not found.');
        $this->assertStringNotContainsString('secret-detail-123', $reporter->message($framework));

        $field = new ValidationException('The "category_name" field is required.', 500);
        $this->assertSame('The "category_name" field is required.', $reporter->message($field));
    }
}

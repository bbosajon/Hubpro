<?php

namespace Tests\Feature\Payment\Support;

use App\Events\AddFundToWalletEvent;
use App\Http\Middleware\VerifyCsrfToken;
use App\Models\PaymentRequest;
use App\Utils\Convert;
use App\Utils\RequestMemo;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

trait InteractsWithAddonGatewayGuard
{
    protected const STUB_URI_PREFIX = '__payment-gateway-guard-test/';

    protected const ADD_FUND_HOOK = 'add_fund_to_wallet_success';

    protected int $addonControllerCalls = 0;

    protected array $addonControllerInputs = [];

    protected function prepareAddonGatewayGuard(): void
    {
        RequestMemo::flush();
        Event::fake([AddFundToWalletEvent::class]);
        DB::table('business_settings')->updateOrInsert(['type' => 'wallet_status'], ['value' => 1]);
        DB::table('add_fund_bonus_categories')->update(['is_active' => 0]);
        $this->addonControllerCalls = 0;
        $this->addonControllerInputs = [];
    }

    protected function registerAddonStubRoute(string $name, array $methods, Closure $action): string
    {
        $uri = self::STUB_URI_PREFIX.str_replace('.', '/', $name);

        Route::middleware('web')
            ->match($methods, $uri, function (Request $request) use ($action) {
                $this->addonControllerCalls++;
                $this->addonControllerInputs = $request->all();

                return $action($request);
            })
            ->withoutMiddleware([VerifyCsrfToken::class])
            ->name($name);

        app('router')->getRoutes()->refreshNameLookups();

        return '/'.$uri;
    }

    protected function settleLikeTheAddon(string $paymentRequestId, string $paymentMethod, string $transactionId): string
    {
        DB::table('payment_requests')->where('id', $paymentRequestId)->update([
            'payment_method' => $paymentMethod,
            'is_paid' => 1,
            'transaction_id' => $transactionId,
        ]);

        $paymentRequest = PaymentRequest::query()->find($paymentRequestId);
        if ($paymentRequest !== null && function_exists($paymentRequest->success_hook)) {
            call_user_func($paymentRequest->success_hook, $paymentRequest);
        }

        return 'addon-settled';
    }

    protected function insertWalletCustomer(): int
    {
        return (int) DB::table('users')->insertGetId([
            'name' => 'Gateway guard customer', 'f_name' => 'Gateway', 'l_name' => 'Guard', 'email' => 'gateway-guard-'.Str::lower(Str::random(10)).'@example.com',
            'phone' => '01'.random_int(100000000, 999999999), 'password' => bcrypt(Str::random(16)), 'wallet_balance' => 0, 'loyalty_point' => 0,
            'is_active' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function insertTopUpRequest(
        int $customerId,
        string $paymentMethod,
        string|float $amount,
        string $currency,
        int $isPaid = 0,
        ?string $gatewayReference = null,
        ?string $transactionId = null,
        ?string $attributeId = null,
    ): PaymentRequest {
        $id = (string) Str::uuid();

        DB::table('payment_requests')->insert([
            'id' => $id,
            'payer_id' => (string) $customerId,
            'receiver_id' => '100',
            'payment_amount' => $amount,
            'success_hook' => self::ADD_FUND_HOOK,
            'failure_hook' => 'add_fund_to_wallet_fail',
            'currency_code' => $currency,
            'payment_method' => $paymentMethod,
            'gateway_reference' => $gatewayReference,
            'transaction_id' => $transactionId,
            'attribute' => 'add_funds_to_wallet',
            'attribute_id' => $attributeId ?? (string) idate('U'),
            'additional_data' => json_encode(['payment_mode' => 'web']),
            'payer_information' => json_encode(['name' => 'Gateway Guard', 'email' => 'guard@example.com', 'phone' => '0100000000']),
            'is_paid' => $isPaid,
            'payment_platform' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return PaymentRequest::query()->findOrFail($id);
    }

    protected function storeGatewayCredentials(string $gateway, array $values): void
    {
        $row = ['mode' => 'test', 'test_values' => json_encode($values), 'live_values' => json_encode($values), 'is_active' => 1];
        $query = DB::table('addon_settings')->where('key_name', $gateway)->where('settings_type', 'payment_config');

        $query->exists()
            ? $query->update($row)
            : DB::table('addon_settings')->insert([...$row, 'id' => (string) Str::uuid(), 'key_name' => $gateway, 'settings_type' => 'payment_config', 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function activateGateway(string $gateway): void
    {
        DB::table('addon_settings')->where('key_name', $gateway)->where('settings_type', 'payment_config')->exists()
            ? DB::table('addon_settings')->where('key_name', $gateway)->where('settings_type', 'payment_config')->update(['is_active' => 1])
            : $this->storeGatewayCredentials(gateway: $gateway, values: []);
    }

    protected function deactivateGateway(string $gateway): void
    {
        DB::table('addon_settings')->where('key_name', $gateway)->where('settings_type', 'payment_config')->update(['is_active' => 0]);
    }

    protected function walletBalance(int $customerId): float
    {
        return (float) DB::table('users')->where('id', $customerId)->value('wallet_balance');
    }

    protected function expectedWalletCredit(float $amount, string $currency): float
    {
        return (float) Convert::usdPaymentModule($amount, $currency);
    }

    protected function assertUnapplied(PaymentRequest $paymentRequest, int $customerId, string $reason): void
    {
        $row = DB::table('payment_requests')->where('id', $paymentRequest->id)->first(['is_paid', 'unapplied_reason']);

        $this->assertSame(1, (int) $row->is_paid);
        $this->assertSame($reason, $row->unapplied_reason);
        $this->assertSame(0.0, $this->walletBalance(customerId: $customerId));
    }

    protected function addonRouteUri(string $name): ?string
    {
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if ($route->getName() === $name && str_starts_with((string) $route->getControllerClass(), 'Modules\\Gateways\\')) {
                return '/'.$route->uri();
            }
        }

        return null;
    }

    protected function assertNotSettled(PaymentRequest $paymentRequest, int $customerId, int $expectedPaidFlag = 0): void
    {
        $this->assertSame($expectedPaidFlag, (int) DB::table('payment_requests')->where('id', $paymentRequest->id)->value('is_paid'));
        $this->assertSame(0.0, $this->walletBalance(customerId: $customerId));
        $this->assertSame(0, $this->addonControllerCalls);
    }
}

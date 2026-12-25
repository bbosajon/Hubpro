<?php

namespace Tests\Feature\Translation;

use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\User;
use App\Services\New\OrderService;
use Carbon\CarbonInterval;
use Devrabiul\ToastMagic\ToastMagic;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class StorefrontMessageWordingTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const RETRY_MESSAGE_SOURCES = [
        'app/Http/Controllers/Web/v6/Auth/ForgotPasswordController.php',
        'app/Http/Controllers/Web/v6/Auth/PasswordResetController.php',
        'app/Http/Controllers/Web/v6/Auth/LoginController.php',
        'app/Http/Controllers/Web/v6/Auth/LoginVerificationController.php',
        'app/Http/Controllers/Web/v6/Auth/RegisterOtpController.php',
        'app/Http/Controllers/Web/v6/Auth/SocialAuthController.php',
        'app/Http/Controllers/Admin/Auth/LoginController.php',
        'app/Http/Controllers/Vendor/Auth/ForgotPasswordController.php',
        'app/Http/Controllers/Web/v6/DigitalProductDownloadController.php',
    ];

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

    public function test_the_retry_wait_reads_as_a_separate_word_in_every_language(): void
    {
        $wait = CarbonInterval::seconds(60)->cascade()->forHumans();

        foreach (['Please try again after :time', 'Too many attempts. Please try again after :time'] as $key) {
            $message = translate($key, ['time' => $wait]);

            $this->assertStringContainsString($wait, $message);
            $this->assertStringNotContainsString(':time', $message);

            foreach (glob(base_path('resources/lang/*/messages.php')) as $languageFile) {
                $this->assertStringContainsString(':time', (include $languageFile)[$key] ?? '', $languageFile.' '.$key);
            }
        }

        session(['local' => 'en']);
        $this->assertSame('Please try again after 1 minute', translate('Please try again after :time', ['time' => '1 minute']));
    }

    public static function retryMessageSources(): array
    {
        return collect(self::RETRY_MESSAGE_SOURCES)->mapWithKeys(fn (string $path): array => [$path => [$path]])->all();
    }

    #[DataProvider('retryMessageSources')]
    public function test_no_auth_retry_toast_glues_the_wait_onto_the_text(string $path): void
    {
        $source = file_get_contents(base_path($path));

        $this->assertDoesNotMatchRegularExpression("/translate\\('[^']*try again after'\\)\\s*\\./", $source, $path);
    }

    public static function posOrderOwners(): array
    {
        return [
            'admin' => [OrderService::SELLER_IS_ADMIN, 'This order was created by the admin from POS. Please contact the admin to know more details.'],
            'vendor' => [OrderService::SELLER_IS_SELLER, 'This order was created by the vendor from POS. Please contact the vendor to know more details.'],
        ];
    }

    #[DataProvider('posOrderOwners')]
    public function test_tracking_a_pos_order_explains_who_created_it_in_one_sentence(string $sellerIs, string $message): void
    {
        $customer = $this->requireFixture(User::query()->where('id', '>', 0)->orderBy('id')->first(), 'customer');
        $order = $this->createPosOrder(customer: $customer, sellerIs: $sellerIs);

        $this->actingAs($customer, 'customer')
            ->withSession(['local' => 'en'])
            ->get(route('track-order.result-view', ['order_id' => $order->id, 'from_order_details' => 1]))
            ->assertRedirect();

        $messages = collect(session(ToastMagic::SESSION_KEY, []))->pluck('message')->all();

        $this->assertSame([$message], $messages);
    }

    public function test_the_closed_shop_notice_is_one_translated_sentence(): void
    {
        $key = 'This shop is temporarily closed or on vacation. You cannot add products to the cart from this shop for now.';

        foreach ([
            'resources/themes/theme_aster/theme-views/product/details.blade.php',
            'resources/themes/theme_aster/theme-views/layouts/app.blade.php',
            'resources/themes/theme_aster/theme-views/layouts/partials/modal/_quick-view-data.blade.php',
            'app/Http/Controllers/Web/v6/CartReorderController.php',
        ] as $path) {
            $source = file_get_contents(base_path($path));

            $this->assertStringContainsString("translate('".$key."')", $source, $path);
            $this->assertStringNotContainsString("translate('This shop is temporarily closed or on vacation').", $source, $path);
            $this->assertStringNotContainsString("translate('You cannot add products to the cart from this shop for now')", $source, $path);
        }

        foreach (glob(base_path('resources/lang/*/messages.php')) as $languageFile) {
            $this->assertArrayHasKey($key, include $languageFile, $languageFile);
        }
    }

    private function createPosOrder(User $customer, string $sellerIs): Order
    {
        $template = $this->requireFixture(Order::query()->orderBy('id')->first(), 'order');
        $order = $template->replicate();
        $order->forceFill([
            'id' => (int) Order::query()->max('id') + random_int(100000, 900000),
            'customer_id' => $customer->id,
            'is_guest' => 0,
            'order_type' => OrderService::SOURCE_POS,
            'seller_is' => $sellerIs,
            'order_group_id' => 'pos-wording-'.Str::lower(Str::random(16)),
            'created_at' => now(),
        ])->save();

        $detailTemplate = $this->requireFixture(OrderDetail::query()->orderBy('id')->first(), 'order detail');
        $detail = $detailTemplate->replicate();
        $detail->forceFill(['order_id' => $order->id])->save();

        return $order;
    }
}

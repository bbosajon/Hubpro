<?php

namespace Tests\Feature\Customer;

use App\Models\User;
use App\Services\New\Auth\CustomerAuthService;
use App\Services\New\CustomerService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class CustomerReferralCodeTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const REFERRAL_CODE_PATTERN = '/^[A-Z0-9]{20}$/';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Passport::$validateKeyPermissions = false;
    }

    protected function tearDown(): void
    {
        Passport::$validateKeyPermissions = true;

        parent::tearDown();
    }

    #[Test]
    public function a_customer_added_by_an_admin_vendor_or_pos_gets_a_referral_code_like_a_registered_one(): void
    {
        $added = app(CustomerService::class)->create(data: ['f_name' => 'Added', 'l_name' => 'Customer', 'email' => 'added.'.uniqid().'@example.test', 'phone' => '+8801'.random_int(100000000, 999999999)]);
        $registered = app(CustomerAuthService::class)->create(data: ['f_name' => 'Registered', 'email' => 'registered.'.uniqid().'@example.test', 'phone' => '+8801'.random_int(100000000, 999999999)]);

        $this->assertMatchesRegularExpression(self::REFERRAL_CODE_PATTERN, (string) $added->referral_code);
        $this->assertMatchesRegularExpression(self::REFERRAL_CODE_PATTERN, (string) $registered->referral_code);
        $this->assertNotSame($added->referral_code, $registered->referral_code);
    }

    #[Test]
    public function a_customer_registered_at_checkout_without_a_code_gets_one(): void
    {
        $customer = app(CustomerService::class)->createFromCheckoutRegistration(registration: [
            'name' => 'Checkout', 'l_name' => 'Customer', 'email' => 'checkout.'.uniqid().'@example.test',
            'phone' => '+8801'.random_int(100000000, 999999999), 'password' => 'password',
        ]);

        $this->assertMatchesRegularExpression(self::REFERRAL_CODE_PATTERN, (string) $customer->referral_code);
    }

    #[Test]
    public function reading_the_v6_profile_backfills_a_missing_referral_code_once(): void
    {
        $customer = $this->customerWithoutReferralCode();

        $first = $this->getJson('api/v6/customer/profile', [...$this->actingAsCustomer($customer), 'lang' => 'en'])->assertOk()->json('content.data.referral_code');
        $second = $this->getJson('api/v6/customer/profile', [...$this->actingAsCustomer($customer), 'lang' => 'en'])->assertOk()->json('content.data.referral_code');

        $this->assertMatchesRegularExpression(self::REFERRAL_CODE_PATTERN, (string) $first);
        $this->assertSame($first, $second);
        $this->assertSame($first, DB::table('users')->where('id', $customer->id)->value('referral_code'));
    }

    #[Test]
    public function the_backfill_keeps_an_existing_referral_code(): void
    {
        $customer = $this->customerWithoutReferralCode();
        DB::table('users')->where('id', $customer->id)->update(['referral_code' => 'KEEPTHISCODE']);

        $this->assertSame('KEEPTHISCODE', app(CustomerService::class)->ensureReferralCode(id: $customer->id));
        $this->assertSame('KEEPTHISCODE', DB::table('users')->where('id', $customer->id)->value('referral_code'));
    }

    #[Test]
    public function a_customer_who_has_a_code_is_read_without_any_write(): void
    {
        $customer = $this->customerWithoutReferralCode();
        DB::table('users')->where('id', $customer->id)->update(['referral_code' => 'ALREADYHASCODE']);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $code = app(CustomerService::class)->ensureReferralCode(id: $customer->id);
        $serviceQueries = DB::getQueryLog();
        DB::flushQueryLog();
        $this->getJson('api/v6/customer/profile', [...$this->actingAsCustomer($customer), 'lang' => 'en'])->assertOk()->assertJsonPath('content.data.referral_code', 'ALREADYHASCODE');
        $profileQueries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $this->assertSame('ALREADYHASCODE', $code);
        $this->assertCount(1, $serviceQueries);
        $this->assertFalse($profileQueries->contains(fn (string $query): bool => str_starts_with(strtolower($query), 'update `users`') && str_contains($query, 'referral_code')));
    }

    #[Test]
    public function the_qa_customer_has_a_referral_code(): void
    {
        $outputPath = sys_get_temp_dir().'/e2e-qa-accounts-referral-'.uniqid().'.json';

        try {
            $this->artisan('e2e:qa-accounts', ['--output' => $outputPath])->assertSuccessful();
            $customerId = json_decode(File::get($outputPath), true)['customer']['id'];
        } finally {
            File::delete($outputPath);
        }

        $this->assertMatchesRegularExpression(self::REFERRAL_CODE_PATTERN, (string) DB::table('users')->where('id', $customerId)->value('referral_code'));
    }

    private function customerWithoutReferralCode(): User
    {
        return User::query()->findOrFail(DB::table('users')->insertGetId([
            'f_name' => 'No', 'l_name' => 'Code', 'phone' => '+8801'.random_int(100000000, 999999999),
            'email' => 'no.code.'.uniqid().'@example.test', 'password' => bcrypt('password'), 'is_active' => 1,
            'referral_code' => null, 'created_at' => now(), 'updated_at' => now(),
        ]));
    }
}

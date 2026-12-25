<?php

namespace Tests\Feature\Api\V6;

use App\Models\GuestUser;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class MissingGuestRecoveryTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const CART_URI = '/api/v6/customer/cart';

    private const DEVICE_TOKEN_URI = '/api/v6/customer/device-token';

    private const ADDRESSES_URI = '/api/v6/customer/addresses';

    private const GUEST_IDENTITY_REQUIRED_MESSAGE = 'Please sign in or start a guest session to continue';

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        Cache::flush();
        RequestMemo::flush();

        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_deleted_default_guest_is_not_recreated(): void
    {
        GuestUser::query()->whereKey(GuestUser::DEFAULT_GUEST_ID)->delete();

        $this->getJson(self::CART_URI.'?guest_id='.GuestUser::DEFAULT_GUEST_ID)->assertUnauthorized();

        $this->assertDatabaseMissing('guest_users', ['id' => GuestUser::DEFAULT_GUEST_ID]);
    }

    public function test_a_pruned_guest_below_the_highest_id_is_not_recreated(): void
    {
        $prunedGuest = GuestUser::query()->create(['ip_address' => '127.0.0.1']);
        GuestUser::query()->create(['ip_address' => '127.0.0.1']);
        $prunedGuest->delete();

        $this->getJson(self::CART_URI.'?guest_id='.$prunedGuest->id)->assertUnauthorized();

        $this->assertDatabaseMissing('guest_users', ['id' => $prunedGuest->id]);
    }

    public function test_a_guest_id_never_issued_is_rejected_and_not_created(): void
    {
        $unissuedId = (int) GuestUser::query()->max('id') + 1000;

        $this->getJson(self::CART_URI.'?guest_id='.$unissuedId)->assertUnauthorized();

        $this->assertDatabaseMissing('guest_users', ['id' => $unissuedId]);
    }

    public function test_a_non_numeric_guest_id_is_rejected(): void
    {
        $guestCount = GuestUser::query()->count();

        $this->getJson(self::CART_URI.'?guest_id=abc')->assertUnauthorized();

        $this->assertSame($guestCount, GuestUser::query()->count());
    }

    public function test_device_token_does_not_recreate_a_deleted_default_guest(): void
    {
        GuestUser::query()->whereKey(GuestUser::DEFAULT_GUEST_ID)->delete();

        $this->putJson(self::DEVICE_TOKEN_URI, [
            'guest_id' => GuestUser::DEFAULT_GUEST_ID,
            'cm_firebase_token' => 'device-token-value',
        ])->assertUnauthorized();

        $this->assertDatabaseMissing('guest_users', ['id' => GuestUser::DEFAULT_GUEST_ID]);
    }

    public function test_the_default_guest_is_never_pruned(): void
    {
        $staleDate = now()->subDays(GuestUser::RETENTION_DAYS + 1);

        GuestUser::query()->whereKey(GuestUser::DEFAULT_GUEST_ID)->delete();
        GuestUser::query()->insert(['id' => GuestUser::DEFAULT_GUEST_ID, 'created_at' => $staleDate, 'updated_at' => $staleDate]);
        $staleGuest = GuestUser::query()->create(['ip_address' => '127.0.0.1']);
        GuestUser::query()->whereKey($staleGuest->id)->update(['created_at' => $staleDate, 'updated_at' => $staleDate]);

        $prunableIds = (new GuestUser)->prunable()->pluck('id');

        $this->assertNotContains(GuestUser::DEFAULT_GUEST_ID, $prunableIds);
        $this->assertContains($staleGuest->id, $prunableIds);
    }

    public function test_the_daily_prune_deletes_only_old_guests_nothing_references(): void
    {
        $staleDate = now()->subDays(GuestUser::RETENTION_DAYS + 1);
        $guestIds = [];

        foreach (['unreferenced', 'recent', 'cart', 'order', 'address', 'view', 'search', 'assistant'] as $kind) {
            $guestIds[$kind] = GuestUser::query()->create(['ip_address' => '127.0.0.1'])->id;
        }

        GuestUser::query()->whereKeyNot($guestIds['recent'])->whereIn('id', $guestIds)
            ->update(['created_at' => $staleDate, 'updated_at' => $staleDate]);

        DB::table('carts')->insert(['customer_id' => $guestIds['cart'], 'is_guest' => 1, 'created_at' => $staleDate]);
        DB::table('orders')->insert(['customer_id' => $guestIds['order'], 'is_guest' => 1, 'created_at' => $staleDate]);
        DB::table('shipping_addresses')->insert(['customer_id' => $guestIds['address'], 'is_guest' => 1, 'created_at' => $staleDate]);
        DB::table('product_views')->insert(['customer_id' => $guestIds['view'], 'is_guest' => 1, 'product_id' => 1, 'viewed_at' => now()]);
        DB::table('customer_searches')->insert(['customer_id' => $guestIds['search'], 'is_guest' => 1, 'keyword' => 'prune-check', 'searched_at' => now()]);

        if (Schema::hasTable(GuestUser::ASSISTANT_SESSION_TABLE)) {
            DB::table(GuestUser::ASSISTANT_SESSION_TABLE)->insert(['guest_id' => (string) $guestIds['assistant'], 'last_activity_at' => now()]);
        }

        DB::table('product_views')->insert(['customer_id' => $guestIds['unreferenced'], 'is_guest' => 0, 'product_id' => 1, 'viewed_at' => now()]);

        $this->artisan('model:prune', ['--model' => [GuestUser::class]])->assertSuccessful();
        $this->artisan('model:prune', ['--model' => [GuestUser::class]])->assertSuccessful();

        $this->assertDatabaseMissing('guest_users', ['id' => $guestIds['unreferenced']]);

        foreach (['recent', 'cart', 'order', 'address', 'view', 'search', 'assistant'] as $kind) {
            $this->assertDatabaseHas('guest_users', ['id' => $guestIds[$kind]]);
        }
    }

    #[DataProvider('guestCallUris')]
    public function test_a_call_with_no_identity_asks_to_sign_in_or_start_a_guest_session(string $uri): void
    {
        $this->getJson($uri, ['lang' => 'en'])
            ->assertUnauthorized()
            ->assertJsonPath('identical_code', 'guest_identity_required_401')
            ->assertJsonPath('errors.0.message', self::GUEST_IDENTITY_REQUIRED_MESSAGE);
    }

    public function test_the_guest_identity_message_is_translated_in_every_language(): void
    {
        foreach (glob(resource_path('lang/*/messages.php')) as $languageFile) {
            $this->assertArrayHasKey(self::GUEST_IDENTITY_REQUIRED_MESSAGE, require $languageFile, $languageFile);
        }

        $this->assertSame(self::GUEST_IDENTITY_REQUIRED_MESSAGE, config('response.guest_identity_required.message'));
    }

    public static function guestCallUris(): array
    {
        return [
            'cart' => [self::CART_URI],
            'addresses' => [self::ADDRESSES_URI],
        ];
    }
}

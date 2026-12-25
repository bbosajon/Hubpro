<?php

namespace Tests\Feature\Translation;

use App\Events\CustomerRegisteredViaReferralEvent;
use App\Listeners\SendReferralRegistrationNotificationListener;
use App\Models\NotificationMessage;
use App\Models\ReferralCustomer;
use App\Models\User;
use App\Services\New\BusinessSettingService;
use App\Traits\PushNotificationTrait;
use App\Utils\RequestMemo;
use Closure;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\Auction\app\DataTransferObjects\AuctionRecipientDTO;
use Modules\Auction\app\Enums\AuctionNotificationKey;
use Modules\Auction\app\Enums\OwnerType;
use Modules\Auction\app\Jobs\SendAuctionNotificationChunkJob;
use Modules\Auction\app\Traits\AuctionOwnerNotificationTrait;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Contract\Auction\Concerns\SeedsAuctions;
use Tests\Feature\Contract\ContractTestCase;

class QueuedListenerLocaleTest extends ContractTestCase
{
    use SeedsAuctions;

    private const PUSH_CLIENT_EMAIL = 'queued-listener-locale@example.com';

    private const BENGALI = 'bn';

    private const ENGLISH = 'en';

    protected function setUp(): void
    {
        parent::setUp();

        $this->activateBengali();
        $this->givenPushCredentials();
        Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'projects/locale/messages/1'])]);
    }

    #[Test]
    public function the_referral_push_title_follows_each_referrers_language_and_the_locale_is_restored(): void
    {
        $localeBefore = App::getLocale();
        $bengaliReferrer = $this->seedCustomer(language: self::BENGALI, token: 'locale-token-bn');
        $englishReferrer = $this->seedCustomer(language: self::ENGLISH, token: 'locale-token-en');

        foreach ([$bengaliReferrer, $englishReferrer] as $referrer) {
            $referralCustomer = ReferralCustomer::query()->create(['user_id' => $this->seedCustomer(language: self::ENGLISH, token: null)->id, 'refer_by' => $referrer->id]);

            (new SendReferralRegistrationNotificationListener)->handle(new CustomerRegisteredViaReferralEvent($referralCustomer, $referrer));

            $this->assertSame($localeBefore, App::getLocale());
        }

        $titles = $this->pushTitlesByToken();

        $this->assertSame('Someone registered using your referral code!', $titles['locale-token-en']);
        $this->assertNotSame($titles['locale-token-en'], $titles['locale-token-bn']);
        $this->assertSame($this->bengaliText(key: 'Someone registered using your referral code!'), $titles['locale-token-bn']);
    }

    #[Test]
    public function the_auction_chunk_job_renders_each_receiver_in_their_own_language(): void
    {
        $outbidMessage = NotificationMessage::query()->updateOrCreate(
            ['business_module' => 'auction', 'key' => AuctionNotificationKey::OUTBID, 'user_type' => OwnerType::CUSTOMER],
            ['message' => null, 'status' => 1],
        );
        $outbidMessage->translations()->delete();
        $localeBefore = App::getLocale();
        $auction = $this->seedAuction();
        $bengali = $this->seedCustomer(language: self::BENGALI, token: 'locale-token-bn');
        $english = $this->seedCustomer(language: self::ENGLISH, token: 'locale-token-en');

        app()->call([new SendAuctionNotificationChunkJob(
            auctionProductId: $auction->id,
            auctionProductSlug: $auction->slug,
            type: AuctionNotificationKey::OUTBID,
            receiverIds: [$bengali->id, $english->id],
            senderId: null,
            senderType: OwnerType::CUSTOMER,
            sourceEventId: 'locale-'.uniqid(),
        ), 'handle']);

        $pushes = $this->pushDataByToken();
        $rows = DB::table('auction_notifications')->where('auction_product_id', $auction->id)->pluck('message', 'receiver_id');

        $this->assertSame('Auction', $pushes['locale-token-en']['title']);
        $this->assertSame($this->bengaliText(key: 'Auction'), $pushes['locale-token-bn']['title']);
        $this->assertNotSame($pushes['locale-token-en']['title'], $pushes['locale-token-bn']['title']);
        $this->assertSame('You have been outbid. Place a higher bid to lead.', $pushes['locale-token-en']['body']);
        $this->assertSame($this->bengaliText(key: 'You have been outbid. Place a higher bid to lead.'), $pushes['locale-token-bn']['body']);
        $this->assertSame($pushes['locale-token-bn']['body'], $rows[$bengali->id]);
        $this->assertSame($pushes['locale-token-en']['body'], $rows[$english->id]);
        $this->assertSame($localeBefore, App::getLocale());
    }

    #[Test]
    public function an_owner_listener_fallback_and_push_title_render_in_the_recipient_language_then_restore_the_locale(): void
    {
        $localeBefore = App::getLocale();
        $listener = $this->ownerNotifier();
        $key = 'locale_test_'.uniqid();

        $messages = collect([self::ENGLISH, self::BENGALI])->mapWithKeys(fn (string $language): array => [
            $language => $listener->message(key: $key, language: $language, fallback: fn (): string => translate('Your auction has ended, please check the result')),
        ]);

        $this->assertSame('Your auction has ended, please check the result', $messages[self::ENGLISH]);
        $this->assertSame($this->bengaliText(key: 'Your auction has ended, please check the result'), $messages[self::BENGALI]);
        $this->assertSame($localeBefore, App::getLocale());

        foreach ([self::BENGALI => 'owner-token-bn', self::ENGLISH => 'owner-token-en'] as $language => $token) {
            $listener->push(recipient: new AuctionRecipientDTO(id: 1, type: OwnerType::CUSTOMER, fcmToken: $token, lang: $language), key: AuctionNotificationKey::NEW_BID);
        }

        $titles = $this->pushTitlesByToken();

        $this->assertSame('Auction', $titles['owner-token-en']);
        $this->assertSame($this->bengaliText(key: 'Auction'), $titles['owner-token-bn']);
        $this->assertSame($localeBefore, App::getLocale());
    }

    #[Test]
    public function every_auction_notification_key_renders_the_same_push_title_as_before_in_english_and_a_stored_translation_locale(): void
    {
        $recorder = $this->titleRecorder();
        $keys = array_values((new \ReflectionClass(AuctionNotificationKey::class))->getConstants());
        $bengaliRows = include base_path('resources/lang/bn/messages.php');
        $translatedKeys = 0;

        foreach ($keys as $key) {
            $english = 'Auction '.str_replace('_', ' ', substr($key, strlen('auction_')));
            $bengali = $bengaliRows[$english] ?? $english;
            $translatedKeys += $bengali === $english ? 0 : 1;

            $this->assertSame($english, $recorder->titleFor(key: $key, language: self::ENGLISH), $key);
            $this->assertSame($bengali, $recorder->titleFor(key: $key, language: self::BENGALI), $key);
        }

        $this->assertGreaterThan(0, $translatedKeys);
        $this->assertSame('not_a_known_key', $recorder->titleFor(key: 'not_a_known_key', language: self::ENGLISH));
    }

    private function titleRecorder(): object
    {
        return new class
        {
            use AuctionOwnerNotificationTrait;

            private array $sent = [];

            public function titleFor(string $key, string $language): string
            {
                $this->dispatchPushToRecipient(recipient: new AuctionRecipientDTO(id: 1, type: OwnerType::CUSTOMER, fcmToken: 'recorded', lang: $language), payload: ['message_key' => $key, 'description' => 'body', 'image' => '', 'type' => $key]);

                return array_pop($this->sent)['notification_title'];
            }

            protected function sendPushNotificationToMultipleDevices(array $tokens, array $payload): void
            {
                $this->sent[] = $payload;
            }

            protected function sendPushNotificationToTopic(array $payload, string $topic): void
            {
                $this->sent[] = $payload;
            }
        };
    }

    private function bengaliText(string $key): string
    {
        $text = (include base_path('resources/lang/bn/messages.php'))[$key] ?? null;

        $this->assertNotNull($text, "The bn locale file has no '{$key}' row");

        return $text;
    }

    private function pushTitlesByToken(): array
    {
        return array_map(fn (array $data): string => $data['title'], $this->pushDataByToken());
    }

    private function pushDataByToken(): array
    {
        return Http::recorded()
            ->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'fcm.googleapis.com'))
            ->mapWithKeys(fn (array $pair): array => [$pair[0]->data()['message']['token'] => $pair[0]->data()['message']['data']])
            ->all();
    }

    private function ownerNotifier(): object
    {
        return new class
        {
            use AuctionOwnerNotificationTrait, PushNotificationTrait;

            public function message(string $key, string $language, Closure $fallback): string
            {
                return $this->resolveNotificationMessage($key, OwnerType::CUSTOMER, $language, $fallback);
            }

            public function push(AuctionRecipientDTO $recipient, string $key): void
            {
                $this->dispatchPushToRecipient($recipient, ['message_key' => $key, 'description' => 'body', 'image' => '', 'type' => $key]);
            }
        };
    }

    private function seedCustomer(string $language, ?string $token): User
    {
        return User::query()->create([
            'f_name' => 'Locale',
            'l_name' => 'Recipient',
            'phone' => '+8801'.random_int(100000000, 999999999),
            'email' => 'locale-'.uniqid().'@example.com',
            'password' => 'not-a-real-hash',
            'app_language' => $language,
            'cm_firebase_token' => $token,
        ]);
    }

    private function activateBengali(): void
    {
        getWebConfig(name: 'queued_listener_locale_loader_'.uniqid());
        $settings = RequestMemo::remember(key: 'web-config:table', resolver: fn () => app(BusinessSettingService::class)->getCachedList());
        $setting = $settings?->firstWhere('type', 'language');
        $languages = [
            ['id' => 1, 'name' => 'english', 'code' => self::ENGLISH, 'direction' => 'ltr', 'status' => 1, 'default' => true],
            ['id' => 2, 'name' => 'Bangla', 'code' => self::BENGALI, 'direction' => 'ltr', 'status' => 1, 'default' => false],
        ];

        $setting?->setAttribute('value', json_encode($languages));
        Cache::flush();

        if (getSystemDefaultLanguage() !== self::ENGLISH || resolveActiveLanguage(code: self::BENGALI) !== self::BENGALI) {
            $this->markTestSkipped('getWebConfig() already memoized the language settings in this process; run this test on its own.');
        }
    }

    private function givenPushCredentials(): void
    {
        RequestMemo::forget(key: 'web-config:value:push_notification_key');
        RequestMemo::remember(key: 'web-config:value:push_notification_key', resolver: fn () => [
            'project_id' => 'locale',
            'client_email' => self::PUSH_CLIENT_EMAIL,
            'private_key' => 'unused-because-the-access-token-is-cached',
        ]);

        Cache::put('fcm_access_token_'.md5(self::PUSH_CLIENT_EMAIL), 'locale-access-token', 600);
    }
}

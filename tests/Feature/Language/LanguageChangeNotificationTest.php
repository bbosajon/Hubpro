<?php

namespace Tests\Feature\Language;

use App\Models\Admin;
use App\Services\New\Language\LanguageChangeNotifyService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Kreait\Firebase\Messaging;
use Kreait\Firebase\Messaging\CloudMessage;
use Mockery\MockInterface;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\Feature\Concerns\PinsBusinessSettings;
use Tests\TestCase;

class LanguageChangeNotificationTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;
    use PinsBusinessSettings;

    private const CURRENT_DEFAULT = 'en';

    private const NEW_DEFAULT = 'sa';

    private const FIREBASE_PARTIALS = [
        'views/layouts/admin/partials/_firebase-script.blade.php',
        'views/layouts/vendor/partials/_firebase-script.blade.php',
        'themes/default/layouts/front-end/partials/_firebase-script.blade.php',
        'themes/theme_aster/theme-views/layouts/_firebase-script.blade.php',
    ];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->pinBusinessSettings(settings: [
            'language' => $this->languages(),
            'pnc_language' => [self::CURRENT_DEFAULT, self::NEW_DEFAULT],
        ]);
    }

    public function test_changing_the_default_language_sends_the_new_state_to_the_topic(): void
    {
        $this->expectNotification(defaultLanguage: self::NEW_DEFAULT, activeLanguages: [self::CURRENT_DEFAULT, self::NEW_DEFAULT]);

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.settings.system-setup.language.update-default-status'), ['code' => self::NEW_DEFAULT])
            ->assertRedirect();

        $this->assertSame(self::NEW_DEFAULT, getSystemDefaultLanguage());
    }

    public function test_choosing_the_current_default_language_sends_nothing(): void
    {
        $this->expectNoNotification();

        $this->actingAs($this->admin(), 'admin')
            ->post(route('admin.settings.system-setup.language.update-default-status'), ['code' => self::CURRENT_DEFAULT])
            ->assertRedirect();
    }

    public function test_turning_a_language_off_sends_the_remaining_active_languages(): void
    {
        $this->expectNotification(defaultLanguage: self::CURRENT_DEFAULT, activeLanguages: [self::CURRENT_DEFAULT]);

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.settings.system-setup.language.update-status'), ['code' => self::NEW_DEFAULT, 'status' => 0])
            ->assertOk();

        $this->assertNotContains(self::NEW_DEFAULT, getActiveLanguageCodes());
    }

    public function test_turning_a_language_on_sends_it_among_the_active_languages(): void
    {
        $this->pinInactiveSecondLanguage();
        $this->expectNotification(defaultLanguage: self::CURRENT_DEFAULT, activeLanguages: [self::CURRENT_DEFAULT, self::NEW_DEFAULT]);

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.settings.system-setup.language.update-status'), ['code' => self::NEW_DEFAULT, 'status' => 1])
            ->assertOk();
    }

    public function test_a_status_request_that_changes_nothing_sends_nothing(): void
    {
        $this->expectNoNotification();

        $this->actingAs($this->admin(), 'admin')
            ->postJson(route('admin.settings.system-setup.language.update-status'), ['code' => self::NEW_DEFAULT, 'status' => 1])
            ->assertOk();
    }

    public function test_the_topic_message_is_data_only_and_carries_the_language_state(): void
    {
        $this->pinBusinessSetting(type: 'push_notification_key', value: [
            'project_id' => 'test-project',
            'client_email' => 'firebase@test-project.iam.gserviceaccount.com',
            'private_key' => 'test-private-key',
        ]);
        $messaging = $this->fakeMessaging();

        $this->assertTrue(app(LanguageChangeNotifyService::class)->notifyChanged(languages: $this->languages(secondLanguageStatus: 0)));

        $this->assertCount(1, $messaging->sent);
        $payload = $messaging->sent[0]->jsonSerialize();
        $this->assertSame(LanguageChangeNotifyService::TOPIC, $payload['topic']);
        $this->assertSame([
            'event' => LanguageChangeNotifyService::EVENT,
            'default_language' => self::CURRENT_DEFAULT,
            'active_languages' => json_encode([self::CURRENT_DEFAULT]),
            'content_languages' => json_encode([self::CURRENT_DEFAULT]),
        ], $payload['data']);
        $this->assertArrayNotHasKey('notification', $payload);
        $platforms = json_decode(json_encode($messaging->sent[0]), true);
        $this->assertSame(['priority' => 'high'], $platforms['android']);
        $this->assertSame([
            'headers' => ['apns-push-type' => 'background', 'apns-priority' => '5'],
            'payload' => ['aps' => ['content-available' => 1]],
        ], $platforms['apns']);
        $this->assertSame(['Urgency' => 'high'], $platforms['webpush']['headers']);
    }

    public function test_no_message_is_sent_without_push_credentials(): void
    {
        $this->pinBusinessSetting(type: 'push_notification_key', value: []);
        $messaging = $this->fakeMessaging();

        $this->assertFalse(app(LanguageChangeNotifyService::class)->notifyChanged(languages: $this->languages()));
        $this->assertCount(0, $messaging->sent);
    }

    public function test_the_fallback_endpoint_returns_the_current_language_state(): void
    {
        $this->pinInactiveSecondLanguage();

        $this->getJson(route('system.language-state'))
            ->assertOk()
            ->assertExactJson([
                'default_language' => self::CURRENT_DEFAULT,
                'active_languages' => [self::CURRENT_DEFAULT],
                'content_languages' => [self::CURRENT_DEFAULT],
            ]);
    }

    public function test_content_languages_list_only_active_content_languages_with_the_default_first(): void
    {
        $this->pinBusinessSetting(type: 'language', value: [
            ['id' => 1, 'name' => 'english', 'code' => self::CURRENT_DEFAULT, 'status' => 1, 'default' => false, 'direction' => 'ltr'],
            ['id' => 2, 'name' => 'arabic', 'code' => self::NEW_DEFAULT, 'status' => 1, 'default' => true, 'direction' => 'rtl'],
            ['id' => 3, 'name' => 'bangla', 'code' => 'bd', 'status' => 1, 'default' => false, 'direction' => 'ltr'],
        ]);
        $this->pinBusinessSetting(type: 'pnc_language', value: [self::CURRENT_DEFAULT, 'hi']);

        $this->getJson(route('system.language-state'))
            ->assertOk()
            ->assertExactJson([
                'default_language' => self::NEW_DEFAULT,
                'active_languages' => [self::CURRENT_DEFAULT, self::NEW_DEFAULT, 'bd'],
                'content_languages' => [self::NEW_DEFAULT, self::CURRENT_DEFAULT],
            ]);

        $state = app(LanguageChangeNotifyService::class)->getState(languages: getWebConfig('language'));
        $this->assertSame(
            [self::NEW_DEFAULT, self::CURRENT_DEFAULT],
            app(LanguageChangeNotifyService::class)->getContentLanguages(state: $state, contentCodes: [self::CURRENT_DEFAULT, 'hi', self::NEW_DEFAULT]),
        );
    }

    public function test_every_panel_subscribes_to_the_language_topic(): void
    {
        $this->assertContains(LanguageChangeNotifyService::TOPIC, getFCMTopicListToSubscribe());
    }

    public function test_the_vendor_panel_subscribes_to_the_language_topic_after_saving_its_token(): void
    {
        $this->pinBusinessSetting(type: 'fcm_credentials', value: ['apiKey' => 'test-api-key', 'projectId' => 'test-project']);

        $html = view('layouts.vendor.partials._firebase-script')->render();

        $this->assertStringContainsString("subscribeToNotificationTopics(['".LanguageChangeNotifyService::TOPIC."'])", $html);
        $this->assertStringContainsString('libs/firebase/language-sync.js', $html);
        $this->assertStringContainsString('data-content-languages="'.e(json_encode(getContentLanguages())).'"', $html);
    }

    public function test_every_firebase_partial_exposes_the_language_state_to_the_live_tab_script(): void
    {
        foreach (self::FIREBASE_PARTIALS as $partial) {
            $source = file_get_contents(resource_path($partial));

            foreach (['data-default-language', 'data-active-languages', 'data-content-languages', 'data-language-iso-codes', 'data-language-state-route', 'language-sync.js'] as $needle) {
                $this->assertStringContainsString($needle, $source, $partial.' is missing '.$needle);
            }
        }
    }

    private function languages(int $secondLanguageStatus = 1): array
    {
        return [
            ['id' => 1, 'name' => 'english', 'code' => self::CURRENT_DEFAULT, 'status' => 1, 'default' => true, 'direction' => 'ltr'],
            ['id' => 2, 'name' => 'arabic', 'code' => self::NEW_DEFAULT, 'status' => $secondLanguageStatus, 'default' => false, 'direction' => 'rtl'],
        ];
    }

    private function pinInactiveSecondLanguage(): void
    {
        $this->pinBusinessSetting(type: 'language', value: $this->languages(secondLanguageStatus: 0));
    }

    private function expectNotification(string $defaultLanguage, array $activeLanguages): void
    {
        $this->partialMock(LanguageChangeNotifyService::class, function (MockInterface $mock) use ($defaultLanguage, $activeLanguages): void {
            $mock->shouldReceive('notifyChanged')->once()->withArgs(
                fn (array $languages): bool => $this->app->make(LanguageChangeNotifyService::class)->getState(languages: $languages) === [
                    'default_language' => $defaultLanguage,
                    'active_languages' => $activeLanguages,
                ],
            )->andReturnTrue();
        });
    }

    private function expectNoNotification(): void
    {
        $this->partialMock(LanguageChangeNotifyService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('notifyChanged');
        });
    }

    private function admin(): Admin
    {
        return $this->requireFixture(Admin::query()->where('admin_role_id', 1)->orderBy('id')->first(), 'super admin');
    }

    private function fakeMessaging(): object
    {
        $messaging = new class
        {
            /** @var array<int, CloudMessage> */
            public array $sent = [];

            public function send(CloudMessage $message): array
            {
                $this->sent[] = $message;

                return [];
            }
        };

        $this->app->instance(Messaging::class, $messaging);

        return $messaging;
    }
}

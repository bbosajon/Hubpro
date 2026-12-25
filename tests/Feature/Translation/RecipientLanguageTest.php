<?php

namespace Tests\Feature\Translation;

use App\Mail\SendMail;
use App\Models\BusinessSetting;
use App\Models\EmailTemplate;
use App\Models\NotificationMessage;
use App\Models\Translation;
use App\Services\New\BusinessSettingService;
use App\Services\New\PushNotificationService;
use App\Traits\EmailTemplateTrait;
use App\Traits\PushNotificationTrait;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class RecipientLanguageTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private const RECIPIENT_LANGUAGE = 'ar';

    private ?string $originalLanguageSetting = null;

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->activateRecipientLanguage();
    }

    protected function tearDown(): void
    {
        $setting = $this->memoizedSettings()?->firstWhere('type', 'language');

        if ($setting !== null && $this->originalLanguageSetting !== null) {
            $setting->setAttribute('value', $this->originalLanguageSetting);
        }

        Cache::flush();

        parent::tearDown();
    }

    public function test_content_language_is_overridden_inside_the_callback_and_restored_after(): void
    {
        $recipientLanguage = $this->recipientLanguage();
        $localeBefore = App::getLocale();

        $seen = useContentLanguage($recipientLanguage, fn (string $language): array => [$language, getDefaultLanguage(), App::getLocale()]);

        $this->assertSame([$recipientLanguage, $recipientLanguage, $recipientLanguage], $seen);
        $this->assertSame($localeBefore, App::getLocale());
        $this->assertSame(getSystemDefaultLanguage(), useContentLanguage('not-a-language', fn (string $language): string => $language));
    }

    public function test_an_email_is_built_in_the_recipient_language(): void
    {
        $recipientLanguage = $this->recipientLanguage();
        $template = $this->requireFixture(EmailTemplate::query()->orderBy('id')->first(), 'email template');
        $template->update(['status' => 1]);
        $template->translations()->delete();
        $this->addTranslation(model: $template, locale: getSystemDefaultLanguage(), key: 'title', value: 'Default language title');
        $this->addTranslation(model: $template, locale: $recipientLanguage, key: 'title', value: 'Recipient language title');
        $this->addTranslation(model: $template, locale: $recipientLanguage, key: 'footer_text', value: 'Recipient footer');
        $this->addTranslation(model: $template, locale: $recipientLanguage, key: 'copyright_text', value: 'Recipient copyright');
        Mail::fake();
        RequestMemo::forget(key: 'web-config:value:mail_config');
        RequestMemo::remember(key: 'web-config:value:mail_config', resolver: fn (): array => ['status' => 1]);

        $mailer = $this->mailer();
        $mailer->send(email: 'recipient@example.com', userType: $template->user_type, templateName: $template->template_name, language: $recipientLanguage);
        $mailer->send(email: 'recipient@example.com', userType: $template->user_type, templateName: $template->template_name, language: null);

        $titles = [];
        Mail::assertSent(SendMail::class, function (SendMail $mail) use (&$titles, $recipientLanguage): bool {
            $sentTemplate = $mail->content()->with['template'];
            $titles[] = $sentTemplate['title'];

            if ($sentTemplate['title'] === 'Recipient language title') {
                $this->assertSame('Recipient footer', $sentTemplate['footer_text']);
                $this->assertSame('Recipient copyright', $sentTemplate['copyright_text']);
            }

            return $recipientLanguage !== '';
        });

        $this->assertSame(['Recipient language title', 'Default language title'], $titles);
    }

    public function test_no_mail_is_sent_and_the_attachment_is_removed_while_mail_is_off(): void
    {
        $template = $this->requireFixture(EmailTemplate::query()->orderBy('id')->first(), 'email template');
        $template->update(['status' => 1]);
        $attachmentPath = tempnam(sys_get_temp_dir(), 'mail-off-');
        Mail::fake();
        foreach (['mail_config', 'mail_config_sendgrid'] as $setting) {
            RequestMemo::forget(key: 'web-config:value:'.$setting);
            RequestMemo::remember(key: 'web-config:value:'.$setting, resolver: fn (): array => ['status' => 0]);
        }

        $this->mailer()->send(email: 'recipient@example.com', userType: $template->user_type, templateName: $template->template_name, language: null, attachmentPath: $attachmentPath);

        Mail::assertNothingSent();
        $this->assertFileDoesNotExist($attachmentPath);
    }

    public function test_a_push_message_falls_back_from_recipient_to_default_language_to_base_text(): void
    {
        $recipientLanguage = $this->recipientLanguage();
        if (! Schema::hasColumn('notification_messages', 'business_module')) {
            $this->markTestSkipped('Test database predates notification_messages.business_module.');
        }

        $message = NotificationMessage::query()->create([
            'business_module' => PushNotificationService::MODULE_RETAIL,
            'user_type' => 'customer',
            'key' => 'recipient_language_test_'.uniqid(),
            'message' => 'Base message',
            'status' => 1,
        ]);
        $pusher = $this->pusher();
        $resolve = fn (): mixed => $pusher->message(key: $message->key, userType: $message->user_type, language: $recipientLanguage, businessModule: $message->business_module);

        $this->assertSame('Base message', $resolve());

        $this->addTranslation(model: $message, locale: getSystemDefaultLanguage(), key: 'message', value: 'Default language message');
        $this->assertSame('Default language message', $resolve());

        $this->addTranslation(model: $message, locale: $recipientLanguage, key: 'message', value: 'Recipient language message');
        $this->assertSame('Recipient language message', $resolve());
    }

    private function recipientLanguage(): string
    {
        if (getSystemDefaultLanguage() === self::RECIPIENT_LANGUAGE || resolveActiveLanguage(code: self::RECIPIENT_LANGUAGE) !== self::RECIPIENT_LANGUAGE) {
            $this->markTestSkipped('getWebConfig() already memoized the language settings in this process; run this test on its own.');
        }

        return self::RECIPIENT_LANGUAGE;
    }

    private function activateRecipientLanguage(): void
    {
        getWebConfig(name: 'recipient_language_test_loader_'.uniqid());
        $settings = $this->memoizedSettings();
        $value = json_encode([
            ['id' => 1, 'name' => 'english', 'code' => 'en', 'direction' => 'ltr', 'status' => 1, 'default' => true],
            ['id' => 2, 'name' => 'Arabic', 'code' => self::RECIPIENT_LANGUAGE, 'direction' => 'rtl', 'status' => 1, 'default' => false],
        ]);
        $setting = $settings?->firstWhere('type', 'language');

        if ($setting === null) {
            $settings?->push(new BusinessSetting(['type' => 'language', 'value' => $value]));
        } else {
            $this->originalLanguageSetting = $setting->getAttribute('value');
            $setting->setAttribute('value', $value);
        }

        Cache::flush();
    }

    private function memoizedSettings(): mixed
    {
        return RequestMemo::remember(key: 'web-config:table', resolver: fn () => app(BusinessSettingService::class)->getCachedList());
    }

    private function addTranslation(object $model, string $locale, string $key, string $value): void
    {
        Translation::query()->create([
            'translationable_type' => $model::class,
            'translationable_id' => $model->id,
            'locale' => $locale,
            'key' => $key,
            'value' => $value,
        ]);
    }

    private function mailer(): object
    {
        return new class
        {
            use EmailTemplateTrait;

            public function send(string $email, string $userType, string $templateName, ?string $language, ?string $attachmentPath = null): void
            {
                $this->sendingMailOrFail(sendMailTo: $email, userType: $userType, templateName: $templateName, data: array_filter(['subject' => 'Subject', 'attachmentPath' => $attachmentPath]), language: $language);
            }
        };
    }

    private function pusher(): object
    {
        return new class
        {
            use PushNotificationTrait;

            public function message(string $key, string $userType, string $language, string $businessModule): mixed
            {
                return $this->pushNotificationMessage(key: $key, userType: $userType, lang: $language, businessModule: $businessModule);
            }
        };
    }
}

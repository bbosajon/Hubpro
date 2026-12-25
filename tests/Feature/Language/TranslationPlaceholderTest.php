<?php

namespace Tests\Feature\Language;

use App\Services\New\Language\LanguageService;
use App\Services\New\Language\TranslationPlaceholderResolver;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TranslationPlaceholderTest extends TestCase
{
    private const LOCALE = 'nl';

    private string $localeDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->localeDirectory = base_path('resources/lang/'.self::LOCALE);
        File::ensureDirectoryExists($this->localeDirectory);
        Cache::forget('translation_provider_primary_rate_limited');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->localeDirectory);
        Cache::forget('translation_provider_primary_rate_limited');

        parent::tearDown();
    }

    #[DataProvider('keptPlaceholders')]
    public function test_a_value_that_keeps_every_placeholder_is_not_flagged(string $key, string $value): void
    {
        $this->assertTrue(hasMatchingTranslationPlaceholders(key: $key, value: $value));
    }

    public static function keptPlaceholders(): array
    {
        return [
            'time is not a placeholder' => ['Opens at 10:30 every day', 'প্রতিদিন 10:30 এ খোলে'],
            'url is not a placeholder' => ['Visit https://example.com today', 'আজ https://example.com দেখুন'],
            'label colon is not a placeholder' => ['Note: read carefully', 'নোট: মনোযোগ দিয়ে পড়ুন'],
            'token glued to a word still substitutes' => ['The email :identity is taken', 'البريد الإلكتروني:identity مستخدم'],
            'token followed by percent' => ['Between :min% and :max%', 'बीच :min% और :max%'],
            'title case variant substitutes' => ['Hello :name', ':Name নমস্কার'],
            'token may move in the sentence' => ['Cart of :customer was saved', ':customer का कार्ट सहेजा गया'],
        ];
    }

    #[DataProvider('brokenPlaceholders')]
    public function test_a_value_that_renamed_or_dropped_a_placeholder_is_flagged(string $key, string $value, array $missing): void
    {
        $this->assertSame($missing, missingTranslationPlaceholders(key: $key, value: $value));
    }

    public static function brokenPlaceholders(): array
    {
        return [
            'bengali token' => ['Cart of :customer was saved to hold orders', 'এর কার্ট :গ্রাহক অর্ডার ধরে রাখার জন্য সংরক্ষণ করা হয়েছিল', ['customer']],
            'hindi token' => ['Cart of :customer was saved to hold orders', ':ग्राहक का कार्ट ऑर्डर रखने के लिए सहेजा गया था', ['customer']],
            'arabic token' => ['Your account has been :status', 'حسابك كان :الحالة', ['status']],
            'one of two dropped' => ['Showing :from-:to of :total records', ':from-:to रिकॉर्ड', ['total']],
        ];
    }

    public function test_the_resolver_restores_a_single_translated_token_in_place(): void
    {
        $outcome = app(TranslationPlaceholderResolver::class)->repair(
            key: 'Cart of :customer was saved to hold orders',
            value: 'এর কার্ট :গ্রাহক অর্ডার ধরে রাখার জন্য সংরক্ষণ করা হয়েছিল',
        );

        $this->assertNull($outcome['reason']);
        $this->assertSame('এর কার্ট :customer অর্ডার ধরে রাখার জন্য সংরক্ষণ করা হয়েছিল', $outcome['value']);
    }

    public function test_the_resolver_maps_two_reordered_tokens_through_the_locale_dictionary(): void
    {
        $outcome = app(TranslationPlaceholderResolver::class)->repair(
            key: 'Admin keeps :percent of every :amount earned',
            value: 'व्यवस्थापक अर्जित की गई प्रत्येक :राशि का :प्रतिशत अपने पास रखता है',
            dictionary: ['Percent' => 'प्रतिशत', 'Amount' => 'राशि'],
        );

        $this->assertSame('व्यवस्थापक अर्जित की गई प्रत्येक :amount का :percent अपने पास रखता है', $outcome['value']);
    }

    public function test_the_resolver_consumes_a_detached_colon_and_a_multi_word_translation(): void
    {
        $resolver = app(TranslationPlaceholderResolver::class);

        $detached = $resolver->repair(
            key: 'The image must not be larger than :size MB',
            value: 'يجب ألا يزيد حجم الصورة عن: الحجم ميغابايت',
            dictionary: ['Size' => 'الحجم'],
        );
        $multiWord = $resolver->repair(
            key: 'Expired: :expired · Scheduled: :scheduled',
            value: 'মেয়াদ শেষ: : মেয়াদ শেষ · নির্ধারিত: : নির্ধারিত',
            dictionary: ['Expired' => 'মেয়াদ শেষ', 'Scheduled' => 'নির্ধারিত'],
        );

        $this->assertSame('يجب ألا يزيد حجم الصورة عن :size ميغابايت', $detached['value']);
        $this->assertSame('মেয়াদ শেষ: :expired · নির্ধারিত: :scheduled', $multiWord['value']);
    }

    public function test_the_resolver_refuses_to_guess_a_dropped_or_ambiguous_token(): void
    {
        $resolver = app(TranslationPlaceholderResolver::class);

        $dropped = $resolver->repair(key: 'Created at :date', value: 'তারিখে তৈরি করা হয়েছে');
        $ambiguous = $resolver->repair(key: 'Sold :sold of :listed listed', value: 'बेचा :एक :दो किया गया');
        $claimedWord = $resolver->repair(
            key: 'Of :count available modules',
            value: ':उपलब्ध मॉड्यूलों की गिनती करें',
            dictionary: ['Available' => 'उपलब्ध'],
        );

        $this->assertSame(TranslationPlaceholderResolver::REASON_PLACEHOLDER_DROPPED, $dropped['reason']);
        $this->assertSame(TranslationPlaceholderResolver::REASON_PLACEHOLDER_AMBIGUOUS, $ambiguous['reason']);
        $this->assertSame(TranslationPlaceholderResolver::REASON_PLACEHOLDER_AMBIGUOUS, $claimedWord['reason']);
        $this->assertNull($dropped['value']);
    }

    public function test_the_command_reports_without_writing_and_repairs_with_fix(): void
    {
        $this->writeLocale(messages: [
            'Customer' => 'গ্রাহক',
            'Cart of :customer was saved' => 'এর কার্ট :গ্রাহক সংরক্ষণ করা হয়েছিল',
            'Created at :date' => 'তারিখে তৈরি করা হয়েছে',
            'Plain text' => 'সাধারণ লেখা',
        ], newMessages: ['Pending :name row' => 'Pending :নাম row']);
        $before = File::get($this->localeDirectory.'/messages.php');

        $this->artisan('lang:repair-placeholders', ['--locale' => self::LOCALE])->assertSuccessful();
        $this->assertSame($before, File::get($this->localeDirectory.'/messages.php'));

        $this->artisan('lang:repair-placeholders', ['--locale' => self::LOCALE, '--fix' => true])->assertSuccessful();
        $messages = include $this->localeDirectory.'/messages.php';
        $newMessages = include $this->localeDirectory.'/new-messages.php';

        $this->assertSame('এর কার্ট :customer সংরক্ষণ করা হয়েছিল', $messages['Cart of :customer was saved']);
        $this->assertArrayNotHasKey('Created at :date', $messages);
        $this->assertSame('Created at :date', $newMessages['Created at :date']);
        $this->assertSame('Pending :name row', $newMessages['Pending :name row']);
        $this->assertSame('সাধারণ লেখা', $messages['Plain text']);
    }

    public function test_auto_translate_protects_placeholders_from_the_provider_and_restores_them(): void
    {
        $this->writeLocale(messages: [], newMessages: ['Cart of :customer was saved' => 'Cart of :customer was saved']);
        $sentToProvider = null;
        Http::fake(function (Request $request) use (&$sentToProvider) {
            $sentToProvider = $this->providerQuery(request: $request);

            return Http::response([[[str_replace('Cart of', 'এর কার্ট', $sentToProvider), $sentToProvider]]]);
        });

        $translation = app(LanguageService::class)->translateKey(language: self::LOCALE, key: 'Cart of :customer was saved');

        $this->assertStringNotContainsString(':customer', (string) $sentToProvider);
        $this->assertNull($translation['reason']);
        $this->assertSame('এর কার্ট :customer was saved', $translation['value']);
    }

    public function test_auto_translate_writes_nothing_when_the_provider_loses_a_placeholder(): void
    {
        $this->writeLocale(messages: [], newMessages: ['Cart of :customer was saved' => 'Cart of :customer was saved']);
        Http::fake(fn () => Http::response([[['এর কার্ট গ্রাহক সংরক্ষণ করা হয়েছিল', 'x']]]));

        $translation = app(LanguageService::class)->translateKey(language: self::LOCALE, key: 'Cart of :customer was saved');

        $this->assertSame(LanguageService::REASON_PLACEHOLDERS_CHANGED, $translation['reason']);
        $this->assertArrayHasKey('Cart of :customer was saved', include $this->localeDirectory.'/new-messages.php');
        $this->assertSame([], include $this->localeDirectory.'/messages.php');
    }

    public function test_bulk_translate_keeps_a_row_pending_when_its_placeholder_is_lost(): void
    {
        $this->writeLocale(messages: [], newMessages: [
            'Hello :name' => 'Hello :name',
            'Plain row' => 'Plain row',
        ]);
        Http::fake(function (Request $request) {
            $lines = explode("\n", $this->providerQuery(request: $request));
            $translated = array_map(fn (string $line): string => str_contains($line, '{0}') ? 'নমস্কার নাম' : 'অনূদিত '.$line, $lines);

            return Http::response([[[implode("\n", $translated), 'x']]]);
        });

        app(LanguageService::class)->translateAllMessages(language: self::LOCALE, budgetSeconds: 5);

        $this->assertSame(['Plain row' => 'অনূদিত Plain row'], include $this->localeDirectory.'/messages.php');
        $this->assertSame(['Hello :name' => 'Hello :name'], include $this->localeDirectory.'/new-messages.php');
    }

    public function test_saving_a_hand_translation_that_drops_a_placeholder_is_refused(): void
    {
        $this->writeLocale(messages: [], newMessages: ['Cart of :customer was saved' => 'Cart of :customer was saved']);
        $service = app(LanguageService::class);

        $refused = $service->saveTranslation(language: self::LOCALE, key: 'Cart of :customer was saved', value: 'এর কার্ট :গ্রাহক');
        $saved = $service->saveTranslation(language: self::LOCALE, key: 'Cart of :customer was saved', value: 'এর কার্ট :customer');

        $this->assertSame(LanguageService::REASON_PLACEHOLDERS_CHANGED, $refused['reason']);
        $this->assertSame(['customer'], $refused['missing']);
        $this->assertNull($saved['reason']);
        $this->assertTrue($saved['promoted']);
        $this->assertSame(['Cart of :customer was saved' => 'এর কার্ট :customer'], include $this->localeDirectory.'/messages.php');
    }

    private function providerQuery(Request $request): string
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return (string) $query['q'];
    }

    private function writeLocale(array $messages, array $newMessages): void
    {
        writeLanguageMessagesFile(path: $this->localeDirectory.'/messages.php', messages: $messages);
        writeLanguageMessagesFile(path: $this->localeDirectory.'/new-messages.php', messages: $newMessages);
        refreshStaleLanguageFileOpcache(force: true);
    }
}

<?php

namespace Tests\Feature\HelpAndSupport;

use App\Models\Contact;
use App\Utils\RequestMemo;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;

class AdminContactReadStatusTest extends TestCase
{
    use DatabaseTransactions;
    use InteractsWithApiTestEnvironment;

    private array $languageFiles = [];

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

    public function test_an_unread_message_row_is_highlighted_and_labelled_unread(): void
    {
        $html = $this->renderTable(contact: $this->contact(seen: false));

        $this->assertStringContainsString('contact-row-unread', $html);
        $this->assertStringContainsString('fi-rr-envelope-dot', $html);
        $this->assertStringContainsString('Unread', $html);
    }

    public function test_a_read_message_row_is_labelled_read_without_highlight(): void
    {
        $html = $this->renderTable(contact: $this->contact(seen: true));

        $this->assertStringNotContainsString('contact-row-unread', $html);
        $this->assertStringContainsString('fi-rr-envelope-open', $html);
        $this->assertStringNotContainsString('fi-rr-envelope-dot', $html);
    }

    private function contact(bool $seen): Contact
    {
        $contact = new Contact;
        $contact->forceFill([
            'id' => 1,
            'name' => 'Read Status Customer',
            'email' => 'read-status@example.com',
            'mobile_number' => '+10000000001',
            'subject' => 'Read status subject',
            'message' => 'Read status message',
            'seen' => $seen,
            'reply' => null,
            'created_at' => now(),
        ]);

        return $contact;
    }

    private function renderTable(Contact $contact): string
    {
        $contacts = new LengthAwarePaginator(items: [$contact], total: 1, perPage: 10, currentPage: 1);

        return view('admin-views.contacts._table', ['contacts' => $contacts])->render();
    }

    private function rememberLanguageFiles(): void
    {
        foreach ([...(glob(base_path('resources/lang/*/{messages,new-messages}.php'), GLOB_BRACE) ?: []), getBaseLanguageMessagesPath()] as $path) {
            $this->languageFiles[$path] = (string) file_get_contents($path);
        }
    }

    private function restoreLanguageFiles(): void
    {
        foreach ($this->languageFiles as $path => $contents) {
            if (is_file($path) && file_get_contents($path) !== $contents) {
                file_put_contents($path, $contents);
            }
        }
    }
}

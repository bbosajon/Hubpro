<?php

namespace Tests\Feature\Translation;

use Tests\TestCase;

class TranslateNewMessageKeyTest extends TestCase
{
    private const PENDING_KEY = 'Pending sentence waiting for a translator';

    private string $newMessagesPath;

    private array $languageFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->newMessagesPath = base_path('resources/lang/en/new-messages.php');
        $this->rememberLanguageFiles();
    }

    protected function tearDown(): void
    {
        $this->restoreLanguageFiles();

        parent::tearDown();
    }

    public function test_a_placeholder_key_learned_mid_request_renders_its_text_on_every_later_call(): void
    {
        $this->loadNewMessagesGroup();
        $key = 'Freshly learned sentence for :shop '.uniqid();

        $firstRender = translate($key, ['shop' => 'Acme']);
        $secondRender = translate($key, ['shop' => 'Acme']);

        $expected = str_replace(':shop', 'Acme', $key);
        $this->assertSame($expected, $firstRender);
        $this->assertSame($expected, $secondRender);
    }

    public function test_a_plain_key_learned_mid_request_renders_its_text_after_the_memo_is_bypassed(): void
    {
        $this->loadNewMessagesGroup();
        $key = 'Freshly learned plain sentence '.uniqid();

        translate($key);

        $this->assertSame($key, getOrPutTranslateMessageValueByKey(local: 'en', key: $key));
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

        $this->languageFiles = [];
    }

    private function loadNewMessagesGroup(): void
    {
        $existingKey = array_key_first(include $this->newMessagesPath);

        if ($existingKey === null) {
            $existingKey = self::PENDING_KEY;
            file_put_contents($this->newMessagesPath, "<?php\n\nreturn [\n    '".self::PENDING_KEY."' => '".self::PENDING_KEY."',\n];\n");
        }

        __('new-messages.'.$existingKey);
    }
}

<?php

namespace Tests\Feature\Security;

use App\Utils\RichText;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RichTextSanitizerTest extends TestCase
{
    private const TABLE = 'richtext_sanitize_probe';

    private const BACKUP_TABLE = 'richtext_sanitize_probe_body_richtext_backup';

    private const DIRTY = '<p>Hi</p><script>alert(1)</script>';

    protected function setUp(): void
    {
        parent::setUp();

        $this->dropProbeTables();
        Schema::create(self::TABLE, function ($blueprint): void {
            $blueprint->id();
            $blueprint->longText('body')->nullable();
            $blueprint->string('kind')->nullable();
        });
    }

    protected function tearDown(): void
    {
        $this->dropProbeTables();

        parent::tearDown();
    }

    public static function attacks(): array
    {
        return [
            'script tag' => ['<p>a</p><script>alert(1)</script>', 'alert(1)'],
            'event handler' => ['<p onclick="alert(1)">a</p>', 'onclick'],
            'img onerror' => ['<img src="https://x.test/a.png" onerror="alert(1)">', 'onerror'],
            'javascript url' => ['<a href="javascript:alert(1)">x</a>', 'javascript:'],
            'vbscript url' => ['<a href="vbscript:msgbox(1)">x</a>', 'vbscript:'],
            'obfuscated javascript url' => ['<a href="java&#115;cript:alert(1)">x</a>', 'script:'],
            'css expression' => ['<p style="width: expression(alert(1))">x</p>', 'expression'],
            'css javascript url' => ['<p style="background-image:url(javascript:alert(1))">x</p>', 'javascript'],
            'data image' => ['<img src="data:image/svg+xml;base64,PHN2Zz4=">', 'data:'],
            'iframe' => ['<iframe src="https://x.test"></iframe>', 'src='],
            'svg onload' => ['<svg onload="alert(1)"></svg>', 'onload'],
        ];
    }

    #[DataProvider('attacks')]
    public function test_attack_payloads_are_removed(string $payload, string $forbidden): void
    {
        $this->assertStringNotContainsStringIgnoringCase($forbidden, RichText::clean($payload));
    }

    public function test_formatting_survives(): void
    {
        $html = '<h2>Title</h2><p><strong>b</strong> <em>i</em> <u>u</u></p><ul><li>one</li></ul><ol><li>two</li></ol>'
            .'<blockquote>q</blockquote><a href="https://x.test/p" title="t">link</a><a href="mailto:a@x.test">mail</a>'
            .'<img src="https://x.test/a.png" alt="pic" width="10" height="10">'
            .'<table><thead><tr><th colspan="2">h</th></tr></thead><tbody><tr><td rowspan="2">c</td></tr></tbody></table>'
            .'<p style="text-align: center; color: #ff0000">styled</p>';

        $clean = RichText::clean($html);

        foreach (['<h2>', '<strong>', '<em>', '<u>', '<ul>', '<ol>', '<blockquote>', 'href="https://x.test/p"', 'href="mailto:a@x.test"', 'src="https://x.test/a.png"', 'colspan="2"', 'rowspan="2"', '<thead>', 'text-align:center', 'color:#ff0000'] as $expected) {
            $this->assertStringContainsString($expected, $clean);
        }
    }

    public function test_blank_target_links_get_noopener_noreferrer(): void
    {
        $clean = RichText::clean('<a href="https://x.test" target="_blank">x</a>');

        $this->assertStringContainsString('target="_blank"', $clean);
        $this->assertStringContainsString('noopener', $clean);
        $this->assertStringContainsString('noreferrer', $clean);
    }

    public function test_null_and_blank_become_empty_string(): void
    {
        $this->assertSame('', RichText::clean(null));
        $this->assertSame('', RichText::clean('   '));
    }

    public function test_cache_is_written_outside_vendor(): void
    {
        RichText::clean('<p>x</p>');

        $this->assertDirectoryExists(storage_path('framework/cache/htmlpurifier'));
    }

    public function test_dry_run_reports_and_writes_nothing(): void
    {
        $id = DB::table(self::TABLE)->insertGetId(['body' => self::DIRTY]);
        DB::table(self::TABLE)->insert(['body' => '<p>fine</p>']);

        $this->artisan('richtext:sanitize', ['--table' => self::TABLE, '--column' => 'body'])
            ->expectsOutputToContain('scanned 2 rows, 1 would change')
            ->assertSuccessful();

        $this->assertSame(self::DIRTY, DB::table(self::TABLE)->where('id', $id)->value('body'));
        $this->assertFalse(Schema::hasTable(self::BACKUP_TABLE));
    }

    public function test_fix_writes_and_backs_up_originals(): void
    {
        $id = DB::table(self::TABLE)->insertGetId(['body' => self::DIRTY]);
        $untouched = DB::table(self::TABLE)->insertGetId(['body' => '<p>fine</p>']);

        $this->artisan('richtext:sanitize', ['--table' => self::TABLE, '--column' => 'body', '--fix' => true])
            ->expectsOutputToContain('1 rewritten')
            ->assertSuccessful();

        $this->assertStringNotContainsString('script', DB::table(self::TABLE)->where('id', $id)->value('body'));
        $this->assertSame('<p>fine</p>', DB::table(self::TABLE)->where('id', $untouched)->value('body'));
        $this->assertSame(self::DIRTY, DB::table(self::BACKUP_TABLE)->where('row_key', (string) $id)->value('original_value'));
        $this->assertSame(1, DB::table(self::BACKUP_TABLE)->count());
    }

    public function test_where_option_limits_rows(): void
    {
        DB::table(self::TABLE)->insert([['body' => self::DIRTY, 'kind' => 'details'], ['body' => self::DIRTY, 'kind' => 'name']]);

        $this->artisan('richtext:sanitize', ['--table' => self::TABLE, '--column' => 'body', '--where' => ['kind=details']])
            ->expectsOutputToContain('scanned 1 rows, 1 would change')
            ->assertSuccessful();
    }

    public function test_several_where_options_combine_with_and(): void
    {
        DB::table(self::TABLE)->insert([
            ['body' => self::DIRTY, 'kind' => 'details'],
            ['body' => self::DIRTY, 'kind' => 'name'],
            ['body' => '<p>fine</p>', 'kind' => 'details'],
        ]);

        $this->artisan('richtext:sanitize', ['--table' => self::TABLE, '--column' => 'body', '--where' => ['kind=details', 'body='.self::DIRTY]])
            ->expectsOutputToContain('scanned 1 rows, 1 would change')
            ->assertSuccessful();
    }

    public function test_all_option_reports_every_stored_description_target_and_writes_nothing(): void
    {
        $before = DB::table('products')->selectRaw('count(*) as total, sum(crc32(coalesce(details, ""))) as checksum')->first();

        $this->artisan('richtext:sanitize', ['--all' => true])
            ->expectsOutputToContain('products.details: scanned')
            ->expectsOutputToContain('translations.value (key=description, translationable_type=App\Models\Product): scanned')
            ->assertSuccessful();

        $after = DB::table('products')->selectRaw('count(*) as total, sum(crc32(coalesce(details, ""))) as checksum')->first();

        $this->assertEquals($before, $after);
        $this->assertFalse(Schema::hasTable('products_details_richtext_backup'));
    }

    public function test_missing_table_and_column_are_explained(): void
    {
        $this->artisan('richtext:sanitize', ['--table' => self::TABLE])
            ->expectsOutputToContain('Use --all, or give both --table and --column.')
            ->assertExitCode(2);

        $this->artisan('richtext:sanitize')
            ->expectsOutputToContain('Use --all, or give both --table and --column.')
            ->assertExitCode(2);
    }

    public function test_unknown_column_is_refused(): void
    {
        $this->artisan('richtext:sanitize', ['--table' => self::TABLE, '--column' => 'nope; DROP TABLE x'])
            ->assertFailed();
    }

    public static function quillOutput(): array
    {
        return [
            'bullet list' => ['<ol><li data-list="bullet"><span class="ql-ui" contenteditable="false"></span>one</li><li data-list="bullet"><span class="ql-ui" contenteditable="false"></span>two</li></ol>', '<ol><li data-list="bullet"><span class="ql-ui"></span>one</li><li data-list="bullet"><span class="ql-ui"></span>two</li></ol>'],
            'ordered list' => ['<ol><li data-list="ordered"><span class="ql-ui" contenteditable="false"></span>one</li></ol>', '<ol><li data-list="ordered"><span class="ql-ui"></span>one</li></ol>'],
            'check list' => ['<ol><li data-list="checked"><span class="ql-ui" contenteditable="false"></span>a</li><li data-list="unchecked"><span class="ql-ui" contenteditable="false"></span>b</li></ol>', '<ol><li data-list="checked"><span class="ql-ui"></span>a</li><li data-list="unchecked"><span class="ql-ui"></span>b</li></ol>'],
            'alignment' => ['<p class="ql-align-center">c</p><p class="ql-align-right">r</p><p class="ql-align-justify">j</p>', null],
            'indent and direction' => ['<p class="ql-indent-2 ql-direction-rtl ql-align-right">x</p>', null],
            'size and font' => ['<p><span class="ql-size-large ql-font-serif">big</span></p>', null],
            'table with data-row' => ['<table><tbody><tr data-row="row-abc"><td data-row="row-abc">a</td><td data-row="row-abc">b</td></tr></tbody></table>', null],
            'youtube embed' => ['<iframe class="ql-video" frameborder="0" allowfullscreen="allowfullscreen" src="https://www.youtube.com/embed/dQw4w9WgXcQ" width="560" height="315" title="YouTube video player" referrerpolicy="strict-origin-when-cross-origin"></iframe>', '<iframe class="ql-video" frameborder="0" allowfullscreen src="https://www.youtube.com/embed/dQw4w9WgXcQ" width="560" height="315" title="YouTube video player" referrerpolicy="strict-origin-when-cross-origin"></iframe>'],
            'bold italic link' => ['<p><strong>b</strong><em>i</em><u>u</u><s>s</s> <a href="https://x.test/p" rel="noopener noreferrer" target="_blank">l</a></p>', null],
            'code block' => ['<div class="ql-code-block-container"><div class="ql-code-block" data-language="plain">x = 1</div></div>', null],
            'colour' => ['<p><span style="color:#e60000;">red</span></p>', null],
        ];
    }

    #[DataProvider('quillOutput')]
    public function test_real_quill_output_survives(string $html, ?string $expected): void
    {
        $clean = RichText::clean($html);

        $this->assertSame($expected ?? $html, $clean);
    }

    public function test_vimeo_embed_survives_and_foreign_iframes_do_not(): void
    {
        $this->assertStringContainsString('player.vimeo.com/video/1', RichText::clean('<iframe src="https://player.vimeo.com/video/1"></iframe>'));
        $this->assertStringNotContainsString('src=', RichText::clean('<iframe src="https://evil.test/x"></iframe>'));
        $this->assertStringNotContainsString('src=', RichText::clean('<iframe src="http://www.youtube.com/embed/x"></iframe>'));
        $this->assertStringNotContainsString('src=', RichText::clean('<iframe src="javascript:alert(1)"></iframe>'));
        $this->assertStringNotContainsString('src=', RichText::clean('<iframe src="https://www.youtube.com.evil.test/embed/x"></iframe>'));
    }

    public function test_foreign_classes_and_data_list_values_are_removed(): void
    {
        $this->assertSame('<p>x</p>', RichText::clean('<p class="btn btn-danger position-fixed">x</p>'));
        $this->assertStringNotContainsString('data-list', RichText::clean('<ol><li data-list="x&quot; onclick=&quot;a">x</li></ol>'));
    }

    public function test_unique_key_is_required(): void
    {
        $this->artisan('richtext:sanitize', ['--table' => self::TABLE, '--column' => 'body', '--key' => 'kind'])
            ->assertFailed();
    }

    public function test_empty_where_column_is_refused(): void
    {
        foreach (['=details', '', 'kind', ' =x'] as $where) {
            $this->artisan('richtext:sanitize', ['--table' => self::TABLE, '--column' => 'body', '--where' => [$where]])
                ->expectsOutputToContain('column=value')
                ->assertFailed();
        }
    }

    private function dropProbeTables(): void
    {
        Schema::dropIfExists(self::BACKUP_TABLE);
        Schema::dropIfExists(self::TABLE);
    }
}

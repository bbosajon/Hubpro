<?php

namespace Tests\Feature\Security;

use App\Http\Requests\Admin\Setting\Storage\FileUploadRequest;
use App\Http\Requests\Customer\Chatting\SendMessageRequest;
use App\Http\Requests\Shared\Product\EditImageRequest;
use App\Models\Admin;
use App\Services\New\FileManagerService;
use App\Services\New\ProductRetailService;
use App\Traits\FileManagerTrait;
use App\Utils\ImageManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Modules\Builder\app\Http\Requests\Storefront\Profile\SendInboxMessageRequest;
use Tests\Feature\Api\Support\InteractsWithApiTestEnvironment;
use Tests\TestCase;
use ZipArchive;

class UploadSafetyTest extends TestCase
{
    use InteractsWithApiTestEnvironment;

    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private const SVG_BODY = '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"><script>alert(1)</script></svg>';

    private string $archiveFolder;

    private string $zipPath = '';

    private array $temporaryFiles = [];

    protected function setUp(): void
    {
        $this->skipWhenApiDatabaseUnavailable();

        parent::setUp();

        $this->archiveFolder = 'upload-safety-'.uniqid();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/public/'.$this->archiveFolder));

        if ($this->zipPath !== '' && is_file($this->zipPath)) {
            unlink($this->zipPath);
        }

        array_map(fn (string $path) => is_file($path) && unlink($path), $this->temporaryFiles);

        parent::tearDown();
    }

    public function test_a_traversing_path_is_refused_by_the_file_manager_request(): void
    {
        foreach (['../outside', 'a/../../outside', '/etc', '..\\outside', 'C:/windows'] as $path) {
            $validator = Validator::make(['path' => $path, 'images' => ['x']], ['path' => (new FileUploadRequest)->rules()['path']]);

            $this->assertTrue($validator->fails(), $path.' should be refused');
        }

        $this->assertFalse(Validator::make(['path' => 'product/gallery'], ['path' => (new FileUploadRequest)->rules()['path']])->fails());
        $this->assertFalse(Validator::make(['path' => 'public'], ['path' => (new FileUploadRequest)->rules()['path']])->fails());
    }

    public function test_the_file_manager_request_only_takes_zip_archives(): void
    {
        $rules = ['file' => (new FileUploadRequest)->rules()['file']];

        $this->assertTrue(Validator::make(['file' => $this->upload('shell.php', '<?php echo 1;')], $rules)->fails());
        $this->assertTrue(Validator::make(['file' => $this->upload('page.html', '<html></html>')], $rules)->fails());
        $this->assertFalse(Validator::make(['file' => $this->upload('pack.zip', $this->zipWith(['a.png' => 'x']))], $rules)->fails());
    }

    public function test_archive_extraction_skips_php_dot_files_and_traversing_entries(): void
    {
        $zipBytes = $this->zipWith([
            'photo.png' => base64_decode(self::PNG_BASE64),
            'docs/manual.pdf' => '%PDF-1.4',
            'shell.php' => '<?php echo 1;',
            'sub/shell.phtml' => '<?php echo 1;',
            'sub/tool.phar' => 'x',
            '.htaccess' => 'AddType application/x-httpd-php .png',
            '../../escaped.png' => base64_decode(self::PNG_BASE64),
            '__MACOSX/photo.png' => 'x',
        ]);

        $skipped = app(FileManagerService::class)->uploadArchive(
            file: $this->upload('pack.zip', $zipBytes),
            path: $this->archiveFolder,
            storage: FileManagerService::STORAGE_PUBLIC,
        );

        $this->assertSame(6, $skipped);

        $root = storage_path('app/public/'.$this->archiveFolder);

        $this->assertFileExists($root.'/photo.png');
        $this->assertFileExists($root.'/docs/manual.pdf');
        $this->assertFileDoesNotExist($root.'/shell.php');
        $this->assertFileDoesNotExist($root.'/sub/shell.phtml');
        $this->assertFileDoesNotExist($root.'/sub/tool.phar');
        $this->assertFileDoesNotExist($root.'/.htaccess');
        $this->assertFileDoesNotExist($root.'/__MACOSX/photo.png');
        $this->assertFileDoesNotExist(storage_path('app/public/escaped.png'));
        $this->assertFileDoesNotExist(storage_path('app/escaped.png'));
    }

    public function test_archive_extraction_ignores_a_traversing_destination(): void
    {
        app(FileManagerService::class)->uploadArchive(
            file: $this->upload('pack.zip', $this->zipWith(['photo.png' => base64_decode(self::PNG_BASE64)])),
            path: '../'.$this->archiveFolder,
            storage: FileManagerService::STORAGE_PUBLIC,
        );

        $this->assertDirectoryDoesNotExist(storage_path('app/'.$this->archiveFolder));
        $this->assertDirectoryDoesNotExist(storage_path('app/public/'.$this->archiveFolder));
    }

    public function test_an_image_named_html_is_stored_under_the_detected_extension_with_no_raw_copy(): void
    {
        Storage::fake('public');

        $name = ImageManager::upload(
            dir: 'safety/',
            format: 'png',
            image: $this->upload('evil.html', base64_decode(self::PNG_BASE64)),
        );

        $files = Storage::disk('public')->allFiles('safety');

        $this->assertCount(1, $files);
        $this->assertStringEndsNotWith('.html', $files[0]);
        $this->assertSame('safety/'.$name, $files[0]);
    }

    public function test_a_gif_named_html_keeps_the_detected_gif_extension(): void
    {
        Storage::fake('public');

        $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        $name = ImageManager::upload(dir: 'safety/', format: 'webp', image: $this->upload('evil.html', $gif));

        $this->assertStringEndsWith('.gif', $name);
        $this->assertCount(1, Storage::disk('public')->allFiles('safety'));
    }

    public function test_file_upload_never_trusts_the_client_extension(): void
    {
        Storage::fake('public');

        $pngAsHtml = ImageManager::file_upload(dir: 'safety/', format: 'html', file: $this->upload('a.html', base64_decode(self::PNG_BASE64)));
        $phpAsPhp = ImageManager::file_upload(dir: 'safety/', format: 'php', file: $this->upload('b.php', '<?php echo 1;'));
        $htmlAsHtml = ImageManager::file_upload(dir: 'safety/', format: 'html', file: $this->upload('c.html', '<html><script>1</script></html>'));

        $this->assertStringEndsWith('.png', $pngAsHtml);
        $this->assertStringEndsWith('.bin', $phpAsPhp);
        $this->assertStringEndsWith('.bin', $htmlAsHtml);
    }

    public function test_the_trait_file_upload_never_trusts_the_client_extension(): void
    {
        Storage::fake('public');

        $uploader = new class
        {
            use FileManagerTrait;
        };

        $name = $uploader->fileUpload(dir: 'safety/', format: 'php', file: $this->upload('x.php', '<?php echo 1;'));
        $document = $uploader->fileUpload(dir: 'safety/', format: 'pdf', file: $this->upload('doc.pdf', '%PDF-1.4 test'));

        $this->assertStringEndsWith('.bin', $name);
        $this->assertStringEndsWith('.pdf', $document);
    }

    public function test_svg_is_refused_for_non_admin_uploads_and_accepted_when_opted_in(): void
    {
        Storage::fake('public');

        $this->expectException(ValidationException::class);

        try {
            ImageManager::upload(dir: 'safety/', format: 'webp', image: $this->upload('logo.svg', self::SVG_BODY));
        } finally {
            $this->assertSame([], Storage::disk('public')->allFiles('safety'));
        }
    }

    public function test_svg_is_kept_for_an_explicit_opt_in(): void
    {
        Storage::fake('public');

        $name = ImageManager::upload(dir: 'safety/', format: 'webp', image: $this->upload('logo.svg', self::SVG_BODY), allowSvg: true);

        $this->assertStringEndsWith('.svg', $name);
        $this->assertCount(1, Storage::disk('public')->allFiles('safety'));
    }

    public function test_an_admin_session_does_not_let_svg_through_outside_an_admin_route(): void
    {
        Storage::fake('public');

        $admin = Admin::query()->where('admin_role_id', 1)->first() ?? $this->markTestSkipped('No master admin fixture.');
        $this->actingAs($admin, 'admin');

        $this->expectException(ValidationException::class);

        ImageManager::upload(dir: 'safety/', format: 'webp', image: $this->upload('logo.svg', self::SVG_BODY));
    }

    public function test_allowed_svg_is_stripped_of_scripts_handlers_and_script_links(): void
    {
        Storage::fake('public');

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" onload="alert(1)" width="1" height="1">'
            .'<script>alert(1)</script><foreignObject><div>x</div></foreignObject>'
            .'<a xlink:href="javascript:alert(1)"><rect width="1" height="1" onclick="alert(2)"/></a>'
            .'<use href="#ok"/></svg>';

        $name = ImageManager::upload(dir: 'safety/', format: 'webp', image: $this->upload('logo.svg', $svg), allowSvg: true);
        $stored = Storage::disk('public')->get('safety/'.$name);

        $this->assertStringContainsString('<rect', $stored);
        $this->assertStringContainsString('href="#ok"', $stored);
        $this->assertStringNotContainsStringIgnoringCase('script', $stored);
        $this->assertStringNotContainsStringIgnoringCase('foreignobject', $stored);
        $this->assertStringNotContainsStringIgnoringCase('onload', $stored);
        $this->assertStringNotContainsStringIgnoringCase('onclick', $stored);
        $this->assertStringNotContainsStringIgnoringCase('javascript:', $stored);
    }

    public function test_the_image_format_list_drops_svg_unless_asked(): void
    {
        $this->assertStringNotContainsString('svg', getFileUploadFormats());
        $this->assertStringNotContainsString('svg', getRulesStringForImageValidation());
        $this->assertStringContainsString('svg', getFileUploadFormats(allowSvg: true));
    }

    public function test_a_refused_replacement_keeps_the_old_file(): void
    {
        Storage::fake('public');
        Storage::disk('public')->put('safety/old.png', 'old');

        try {
            ImageManager::update(dir: 'safety/', old_image: 'old.png', format: 'webp', image: $this->upload('logo.svg', self::SVG_BODY));
            $this->fail('The svg replacement should be refused.');
        } catch (ValidationException) {
            $this->assertTrue(Storage::disk('public')->exists('safety/old.png'));
        }
    }

    public function test_digital_product_files_keep_their_extension_unless_dangerous(): void
    {
        Storage::fake('public');
        Storage::fake('digital');

        $uploader = new class
        {
            use FileManagerTrait;
        };

        foreach (['ttf', 'otf', 'psd', 'ai', 'eps', 'mobi', 'apk', 'flac', 'json', 'doc', 'xls'] as $extension) {
            $name = $uploader->fileUpload(dir: 'product/digital-product/', format: $extension, file: $this->upload('asset.'.$extension, 'binary-content'));
            $this->assertStringEndsWith('.'.$extension, $name);
        }

        foreach (['php', 'php5', 'phtml', 'phar', 'html', 'htm', 'svg', 'js', 'xml', 'sh', 'exe', 'bat', 'py', 'pl', 'cgi', 'shtml', 'mjs'] as $extension) {
            $name = $uploader->fileUpload(dir: 'product/digital-product/', format: $extension, file: $this->upload('asset.'.$extension, 'x'));
            $this->assertStringEndsWith('.bin', $name);
        }
    }

    public function test_archive_extraction_refuses_a_symlinked_destination(): void
    {
        $outside = storage_path('app/'.$this->archiveFolder.'-outside');
        File::ensureDirectoryExists($outside);
        $link = storage_path('app/public/'.$this->archiveFolder);
        symlink($outside, $link);

        try {
            app(FileManagerService::class)->uploadArchive(
                file: $this->upload('pack.zip', $this->zipWith(['photo.png' => base64_decode(self::PNG_BASE64)])),
                path: $this->archiveFolder,
                storage: FileManagerService::STORAGE_PUBLIC,
            );

            $this->assertFileDoesNotExist($outside.'/photo.png');
        } finally {
            unlink($link);
            File::deleteDirectory($outside);
        }
    }

    public function test_a_normal_image_still_uploads_for_every_caller(): void
    {
        Storage::fake('public');

        $name = ImageManager::upload(dir: 'safety/', format: 'png', image: $this->upload('photo.png', base64_decode(self::PNG_BASE64)));

        $this->assertTrue(Storage::disk('public')->exists('safety/'.$name));
    }

    public function test_svg_is_rejected_in_customer_chat_both_ways(): void
    {
        $svg = $this->upload('logo.svg', self::SVG_BODY);

        foreach (['api/v6/customer/chat', 'customer/chat'] as $uri) {
            $request = SendMessageRequest::create('/'.$uri, 'POST');
            $request->setContainer(app());
            $rules = $request->rules();

            $this->assertTrue(Validator::make(['message' => 'hi', 'media' => [$svg]], ['media.*' => $rules['media.*']])->fails(), $uri);
            $this->assertTrue(Validator::make(['message' => 'hi', 'media' => array_fill(0, 11, $this->png())], ['media' => $rules['media']])->fails(), $uri);
            $this->assertFalse(Validator::make(['message' => 'hi', 'media' => [$this->png()]], ['media.*' => $rules['media.*']])->fails(), $uri);
        }
    }

    public function test_svg_is_rejected_in_the_builder_inbox(): void
    {
        $rules = (new SendInboxMessageRequest)->rules();

        $this->assertTrue(Validator::make(['image' => [$this->upload('logo.svg', self::SVG_BODY)]], ['image.*' => $rules['image.*']])->fails());
        $this->assertFalse(Validator::make(['image' => [$this->png()]], ['image.*' => $rules['image.*']])->fails());
    }

    public function test_svg_is_rejected_in_the_product_gallery(): void
    {
        $rules = (new EditImageRequest(app(ProductRetailService::class)))->rules();

        $this->assertTrue(Validator::make(['images' => [$this->upload('logo.svg', self::SVG_BODY)]], ['images.*' => $rules['images.*']])->fails());
        $this->assertTrue(Validator::make(['images' => array_fill(0, 21, $this->png())], ['images' => $rules['images']])->fails());
        $this->assertFalse(Validator::make(['images' => [$this->png()]], ['images.*' => $rules['images.*']])->fails());
    }

    private function png(): UploadedFile
    {
        return $this->upload('photo.png', base64_decode(self::PNG_BASE64));
    }

    private function upload(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'upload-safety-file');
        file_put_contents($path, $content);
        $this->temporaryFiles[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    private function zipWith(array $entries): string
    {
        $this->zipPath = tempnam(sys_get_temp_dir(), 'upload-safety');
        $zip = new ZipArchive;
        $zip->open($this->zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }

        $zip->close();

        return (string) file_get_contents($this->zipPath);
    }
}

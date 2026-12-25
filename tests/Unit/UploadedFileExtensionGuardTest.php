<?php

namespace Tests\Unit;

use App\Rules\DisallowedExtension;
use App\Traits\FileManagerTrait;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class UploadedFileExtensionGuardTest extends TestCase
{
    public static function executableExtensions(): array
    {
        return [['php'], ['php38'], ['PHP'], ['pHar'], ['phtml'], ['pht'], ['phps'], ['php9'], ['shtml'], ['js'], [''], [' php'], ['php.']];
    }

    public static function permittedExtensions(): array
    {
        return [['jpg'], ['PNG'], ['pdf'], ['docx'], ['xlsx'], ['mp4'], ['zip'], ['txt']];
    }

    #[DataProvider('executableExtensions')]
    public function test_executable_extension_is_disallowed(string $extension): void
    {
        $this->assertTrue(isDisallowedFileExtension(extension: $extension));
    }

    #[DataProvider('permittedExtensions')]
    public function test_regular_extension_is_permitted(string $extension): void
    {
        $this->assertFalse(isDisallowedFileExtension(extension: $extension));
    }

    public function test_disallowed_extension_rule_rejects_php_variant(): void
    {
        $validator = Validator::make(
            ['file' => $this->polyglot(name: 'avatar.php38')],
            ['file' => [new DisallowedExtension]],
        );

        $this->assertTrue($validator->fails());
    }

    public function test_mimes_rule_alone_accepts_image_content_under_php_name(): void
    {
        $validator = Validator::make(
            ['media' => [$this->polyglot(name: 'avatar.php38')]],
            ['media.*' => ['file', 'mimes:gif,jpg,png']],
        );

        $this->assertFalse($validator->fails());
    }

    public function test_extensions_rule_rejects_image_content_under_php_name(): void
    {
        $validator = Validator::make(
            ['media' => [$this->polyglot(name: 'avatar.php38')]],
            ['media.*' => ['file', 'mimes:gif,jpg,png', 'extensions:gif,jpg,png']],
        );

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('media.0', $validator->errors()->toArray());
    }

    public function test_file_upload_never_stores_php_variant_under_its_own_extension(): void
    {
        Storage::fake('public');
        config(['filesystems.storage_default' => 'public']);

        $fileName = $this->uploader()->fileUpload(dir: 'chatting/', format: 'php38', file: $this->polyglot(name: 'avatar.php38'));

        $this->assertStringEndsNotWith('.php38', $fileName);
        $this->assertFalse(isDisallowedFileExtension(extension: pathinfo($fileName, PATHINFO_EXTENSION)));
        Storage::disk('public')->assertExists('chatting/'.$fileName);
    }

    public function test_file_upload_stores_permitted_document(): void
    {
        Storage::fake('public');
        config(['filesystems.storage_default' => 'public']);

        $fileName = $this->uploader()->fileUpload(dir: 'chatting/', format: 'PDF', file: UploadedFile::fake()->create('invoice.PDF', 10, 'application/pdf'));

        $this->assertStringEndsWith('.pdf', $fileName);
        Storage::disk('public')->assertExists('chatting/'.$fileName);
    }

    private function polyglot(string $name): UploadedFile
    {
        $image = imagecreate(1, 1);
        imagecolorallocate($image, 255, 255, 255);
        ob_start();
        imagegif($image);
        $gifBytes = ob_get_clean();

        $path = tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($path, $gifBytes."<?php echo 'shell'; ?>");

        return new UploadedFile(path: $path, originalName: $name, test: true);
    }

    private function uploader(): object
    {
        return new class
        {
            use FileManagerTrait;
        };
    }
}

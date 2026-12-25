<?php

namespace Tests\Feature\Blog;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as FileValidator;
use Modules\Blog\app\Http\Requests\Admin\Blog\AddRequest;
use Modules\Blog\app\Http\Requests\Admin\Blog\UpdateRequest;
use Modules\Blog\app\Http\Requests\Admin\DownloadApp\UpdateRequest as DownloadAppUpdateRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BlogImageFormatTest extends TestCase
{
    public static function requestClasses(): array
    {
        return [
            'add' => [AddRequest::class],
            'update' => [UpdateRequest::class],
        ];
    }

    #[DataProvider('requestClasses')]
    public function test_a_webp_thumbnail_and_meta_image_are_accepted(string $requestClass): void
    {
        $validator = $this->imageValidator(requestClass: $requestClass, files: [
            'image' => UploadedFile::fake()->image('cover.webp', 40, 40),
            'meta_image' => UploadedFile::fake()->image('meta.webp', 40, 40),
        ]);

        $this->assertFalse($validator->fails(), implode(' ', $validator->errors()->all()));
    }

    #[DataProvider('requestClasses')]
    public function test_a_file_that_is_not_an_image_is_refused(string $requestClass): void
    {
        $validator = $this->imageValidator(requestClass: $requestClass, files: [
            'image' => UploadedFile::fake()->create('cover.pdf', 10, 'application/pdf'),
            'meta_image' => UploadedFile::fake()->create('meta.pdf', 10, 'application/pdf'),
        ]);

        $this->assertTrue($validator->errors()->has('image'));
        $this->assertTrue($validator->errors()->has('meta_image'));
    }

    public function test_the_download_app_icon_and_background_accept_webp_and_refuse_other_files(): void
    {
        $rules = array_intersect_key((new DownloadAppUpdateRequest)->rules(), array_flip(['icon', 'image']));

        $accepted = Validator::make([
            'icon' => UploadedFile::fake()->image('icon.webp', 40, 40),
            'image' => UploadedFile::fake()->image('background.png', 40, 40),
        ], $rules);
        $refused = Validator::make([
            'icon' => UploadedFile::fake()->create('icon.php', 1, 'application/x-php'),
            'image' => UploadedFile::fake()->create('background.pdf', 10, 'application/pdf'),
        ], $rules);

        $this->assertFalse($accepted->fails(), implode(' ', $accepted->errors()->all()));
        $this->assertTrue($refused->errors()->has('icon'));
        $this->assertTrue($refused->errors()->has('image'));
    }

    private function imageValidator(string $requestClass, array $files): FileValidator
    {
        $rules = array_intersect_key((new $requestClass)->rules(), array_flip(['image', 'meta_image']));

        return Validator::make($files, $rules);
    }
}

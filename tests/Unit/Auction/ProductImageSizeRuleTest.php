<?php

namespace Tests\Unit\Auction;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Auction\app\Http\Requests\Shared\Product\AddRequest;
use Modules\Auction\app\Http\Requests\Shared\Product\RelaunchRequest;
use Modules\Auction\app\Http\Requests\Shared\Product\SaveRequest;
use Modules\Auction\app\Http\Requests\Shared\Product\UpdateRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ProductImageSizeRuleTest extends TestCase
{
    public static function imageFields(): array
    {
        return [
            'add' => [AddRequest::class, ['thumbnail', 'images.*', 'meta_image']],
            'update' => [UpdateRequest::class, ['thumbnail', 'images.*', 'meta_image']],
            'save' => [SaveRequest::class, ['thumbnail', 'image', 'images.*', 'meta_image']],
            'relaunch' => [RelaunchRequest::class, ['thumbnail', 'images.*', 'meta_image']],
        ];
    }

    #[Test]
    #[DataProvider('imageFields')]
    public function image_fields_use_the_configured_upload_size(string $requestClass, array $fields): void
    {
        $request = $this->makeRequest(requestClass: $requestClass);
        $rules = $request->rules();
        $messages = $request->messages();
        $expectedRule = 'max:'.getFileUploadMaxSize(unit: 'kb');

        foreach ($fields as $field) {
            $fieldRules = is_array($rules[$field]) ? $rules[$field] : explode('|', $rules[$field]);

            $this->assertContains($expectedRule, $fieldRules, "{$requestClass} {$field}");
            $this->assertNotContains('max:2048', $fieldRules, "{$requestClass} {$field}");
            $this->assertStringContainsString((string) getFileUploadMaxSize(), $messages["{$field}.max"], "{$requestClass} {$field}.max");
        }
    }

    private function makeRequest(string $requestClass): FormRequest
    {
        $request = $this->app->build($requestClass);
        $request->initialize(request: [], attributes: [], cookies: [], files: [], server: ['REQUEST_METHOD' => 'POST']);
        $request->setContainer(container: $this->app);

        return $request;
    }
}

<?php

namespace App\Http\Requests\Admin\Setting\Storage;

use App\Http\Requests\BaseRequest;
use Closure;

/**
 * @property-read string $images
 * @property-read string $file
 * @property-read string $path
 */
class FileUploadRequest extends BaseRequest
{
    protected $stopOnFirstFailure = true;

    public function rules(): array
    {
        return [
            'images' => 'required_without:file',
            'images.*' => [
                'mimes:jpg,jpeg,png,gif,webp',
                'max:'.getFileUploadMaxSize(unit: 'kb'),
            ],
            'file' => [
                'required_without:images',
                'file',
                'mimes:zip',
                'max:'.getFileUploadMaxSize(unit: 'kb'),
            ],
            'path' => [
                'required',
                'string',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($this->isUnsafePath(path: (string) $value)) {
                        $fail(translate('The path is invalid'));
                    }
                },
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'images.required_without' => translate('Either images or file required'),
            'images.*.mimes' => translate('Upload file must be jpeg jpg png gif webp format'),
            'images.*.max' => translate('Each uploaded image may not be greater than 2 MB'),
            'file.required_without' => translate('Either images or file required'),
            'file.file' => translate('The uploaded file is invalid'),
            'file.mimes' => translate('Upload file must be zip format'),
            'file.max' => translate('The uploaded file is too large'),
            'path.required' => translate(':field is required', ['field' => translate('The path')]),
            'path.string' => translate('The path is invalid'),
        ];
    }

    private function isUnsafePath(string $path): bool
    {
        $normalized = str_replace('\\', '/', $path);

        return str_contains($path, "\0")
            || str_starts_with($normalized, '/')
            || preg_match('/^[A-Za-z]:/', $normalized) === 1
            || in_array('..', explode('/', $normalized), true);
    }
}

<?php

namespace App\Http\Requests\Admin\Theme;

use App\Http\Requests\BaseRequest;
use App\Services\New\AdminRoleService;

class PublishRequest extends BaseRequest
{
    protected $stopOnFirstFailure = true;

    public function authorize(): bool
    {
        return auth('admin')->user()?->admin_role_id === AdminRoleService::SUPER_ADMIN_ROLE_ID;
    }

    public function rules(): array
    {
        return [
            'theme' => ['required', 'string'],
        ];
    }

    public function messages(): array
    {
        return [
            'theme.required' => translate('The theme is required'),
            'theme.string' => translate('The theme is invalid'),
        ];
    }
}

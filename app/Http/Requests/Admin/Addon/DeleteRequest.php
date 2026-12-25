<?php

namespace App\Http\Requests\Admin\Addon;

use App\Http\Requests\BaseRequest;
use App\Services\New\AddonService;
use App\Services\New\AdminRoleService;
use Illuminate\Validation\Rule;

class DeleteRequest extends BaseRequest
{
    protected $stopOnFirstFailure = true;

    public function authorize(): bool
    {
        return auth('admin')->user()?->admin_role_id === AdminRoleService::SUPER_ADMIN_ROLE_ID;
    }

    public function rules(): array
    {
        return [
            'path' => ['required', 'string', Rule::in(app(AddonService::class)->getInstalledPaths())],
        ];
    }

    public function messages(): array
    {
        return [
            'path.required' => translate('The addon is required'),
            'path.string' => translate('The addon is invalid'),
            'path.in' => translate('The addon is invalid'),
        ];
    }
}

<?php

namespace App\Http\Requests\Admin\Setting\System;

use App\Http\Requests\BaseRequest;
use App\Services\New\AdminRoleService;

class SoftwareUpdateRequest extends BaseRequest
{
    protected $stopOnFirstFailure = true;

    public function authorize(): bool
    {
        return auth('admin')->user()?->admin_role_id === AdminRoleService::SUPER_ADMIN_ROLE_ID;
    }

    public function rules(): array
    {
        return [
            'update_file' => 'required|mimes:zip',
            'username' => 'required',
            'purchase_key' => 'required|uuid',
        ];
    }

    public function messages(): array
    {
        return [
            'update_file.required' => translate('Update file is required'),
            'update_file.mimes' => translate('Update file must be a zip file'),
            'username.required' => translate('Username is required'),
            'purchase_key.required' => translate(':field is required', ['field' => translate('Purchase key')]),
            'purchase_key.uuid' => translate('Purchase key must be a valid uuid'),
        ];
    }
}
